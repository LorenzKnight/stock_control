import asyncio
import logging
import os
import time
from typing import Callable

from openai import APIConnectionError, APIStatusError, APITimeoutError, AsyncOpenAI

from .base import (
    AIProvider,
    AIProviderResult,
    AIStructuredResult,
    T,
)
from ..schemas import SalesReply
from ..agent_errors import (
    AgentFailure,
    INVALID_STRUCTURED_RESPONSE,
    PROVIDER_AUTH_CONFIG,
    PROVIDER_SERVICE_FAILURE,
    PROVIDER_TIMEOUT,
    category_for_http_status,
)

from pydantic import BaseModel


logger = logging.getLogger(__name__)


class OpenRouterProvider(AIProvider):

    # Global default budget for one call, retries included (the SDK
    # client timeout below is only a per-request backstop).
    default_timeout_seconds = 25.0

    def __init__(
        self, clock: Callable[[], float] = time.monotonic
    ) -> None:
        self._clock = clock
        self.model = os.getenv(
            "OPENROUTER_MODEL",
            "openrouter/free",
        )

        api_key = os.getenv(
            "OPENROUTER_API_KEY",
            "",
        ).strip()

        if api_key == "":
            raise AgentFailure(
                "OPENROUTER_API_KEY is not configured.",
                PROVIDER_AUTH_CONFIG,
            )

        self.client = AsyncOpenAI(
            api_key=api_key,
            base_url="https://openrouter.ai/api/v1",
            timeout=25.0,
            max_retries=0,
        )


    async def _create_completion(
        self, *, max_attempts=1, timeout_seconds=None, **kwargs
    ):
        # One global deadline for every attempt and backoff sleep:
        # retries draw on the remaining budget, never multiply it.
        clock = getattr(self, "_clock", time.monotonic)
        budget = (
            timeout_seconds
            if timeout_seconds is not None
            else self.default_timeout_seconds
        )
        if budget <= 0:
            raise AgentFailure("OpenRouter request timed out.", PROVIDER_TIMEOUT)
        deadline = clock() + budget
        for attempt in range(max_attempts):
            remaining = deadline - clock()
            if remaining <= 0:
                raise AgentFailure("OpenRouter request timed out.", PROVIDER_TIMEOUT)
            try:
                return await asyncio.wait_for(
                    self.client.chat.completions.create(
                        timeout=remaining, **kwargs
                    ),
                    timeout=remaining,
                )
            except (asyncio.TimeoutError, TimeoutError):
                if deadline - clock() <= 0 or attempt == max_attempts - 1:
                    raise AgentFailure("OpenRouter request timed out.", PROVIDER_TIMEOUT) from None
                logger.warning("OpenRouter attempt timed out; retrying")
            except (APIConnectionError, APITimeoutError) as error:
                if attempt == max_attempts - 1:
                    raise AgentFailure("OpenRouter request failed.", PROVIDER_SERVICE_FAILURE) from None
                logger.warning("OpenRouter transport failure; retrying (%s)", type(error).__name__)
            except APIStatusError as error:
                if error.status_code not in (408, 409, 429, 500, 502, 503, 504) or attempt == max_attempts - 1:
                    raise AgentFailure(
                        f"OpenRouter returned HTTP {error.status_code}.",
                        category_for_http_status(error.status_code),
                        error.status_code,
                    ) from None
                logger.warning("OpenRouter HTTP %s; retrying", error.status_code)
            backoff = 0.5 * (attempt + 1)
            if deadline - clock() <= backoff:
                raise AgentFailure("OpenRouter request timed out.", PROVIDER_TIMEOUT)
            await asyncio.sleep(backoff)

    async def generate_reply(
        self,
        instructions: str,
        user_input: str,
    ) -> AIProviderResult:

        response = await self._create_completion(
            model=self.model,

            messages=[
                {
                    "role": "system",
                    "content": instructions,
                },
                {
                    "role": "user",
                    "content": user_input,
                },
            ],

            response_format={
                "type": "json_schema",
                "json_schema": {
                    "name": "sales_reply",
                    "strict": True,
                    "schema": SalesReply.model_json_schema(),
                },
            },

            extra_body={
                "provider": {
                    "require_parameters": True
                }
            },
        )


        if getattr(response.choices[0], 'finish_reason', None) == 'length':
            raise AgentFailure('AI provider truncated the response (finish_reason=length).', INVALID_STRUCTURED_RESPONSE)
        content = (
            response.choices[0]
            .message
            .content
        )

        if not content:
            raise AgentFailure(
                "OpenRouter returned an empty sales reply.",
                INVALID_STRUCTURED_RESPONSE,
            )


        try:
            reply = SalesReply.model_validate_json(
                content
            )

        except Exception as error:
            raise AgentFailure(
                "OpenRouter returned an invalid structured sales reply.",
                INVALID_STRUCTURED_RESPONSE,
            ) from error


        return AIProviderResult(
            reply=reply,
            model=response.model or self.model,
        )


    async def generate_structured(
        self,
        instructions: str,
        user_input: str,
        response_model: type[T],
        timeout_seconds: float | None = None,
    ) -> AIStructuredResult[T]:

        response = (
            await self._create_completion(
                max_attempts=2,
                timeout_seconds=timeout_seconds,
                model=self.model,
                messages=[
                    {
                        "role": "system",
                        "content": instructions,
                    },
                    {
                        "role": "user",
                        "content": user_input,
                    },
                ],
                response_format={
                    "type": "json_schema",
                    "json_schema": {
                        "name":
                            "structured_response",

                        "strict":
                            True,

                        "schema":
                            response_model
                            .model_json_schema(),
                    },
                },
                extra_body={
                    "provider": {
                        "require_parameters":
                            True
                    }
                },
            )
        )


        if getattr(response.choices[0], 'finish_reason', None) == 'length':
            raise AgentFailure('AI provider truncated the response (finish_reason=length).', INVALID_STRUCTURED_RESPONSE)
        content = (
            response.choices[0]
            .message
            .content
        )

        if not content:
            raise AgentFailure(
                "OpenRouter returned an "
                "empty structured response.",
                INVALID_STRUCTURED_RESPONSE,
            )


        try:
            data = (
                response_model
                .model_validate_json(
                    content
                )
            )

        except Exception as error:
            raise AgentFailure(
                "OpenRouter returned an invalid "
                "structured response.",
                INVALID_STRUCTURED_RESPONSE,
            ) from error


        return AIStructuredResult(
            data=data,
            model=response.model or self.model,
        )