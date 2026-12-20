import asyncio
import logging
import os

from openai import APIConnectionError, APIStatusError, APITimeoutError, AsyncOpenAI

from .base import (
    AIProvider,
    AIProviderResult,
    AIStructuredResult,
    T,
)
from ..schemas import SalesReply

from pydantic import BaseModel


logger = logging.getLogger(__name__)


class OpenRouterProvider(AIProvider):

    def __init__(self) -> None:
        self.model = os.getenv(
            "OPENROUTER_MODEL",
            "openrouter/free",
        )

        api_key = os.getenv(
            "OPENROUTER_API_KEY",
            "",
        ).strip()

        if api_key == "":
            raise RuntimeError(
                "OPENROUTER_API_KEY is not configured."
            )

        self.client = AsyncOpenAI(
            api_key=api_key,
            base_url="https://openrouter.ai/api/v1",
            timeout=25.0,
            max_retries=0,
        )


    async def _create_completion(self, *, max_attempts=1, **kwargs):
        for attempt in range(max_attempts):
            try:
                return await self.client.chat.completions.create(**kwargs)
            except (APIConnectionError, APITimeoutError) as error:
                if attempt == max_attempts - 1:
                    raise RuntimeError("OpenRouter request failed.") from None
                logger.warning("OpenRouter transport failure; retrying (%s)", type(error).__name__)
            except APIStatusError as error:
                if error.status_code not in (408, 409, 429, 500, 502, 503, 504) or attempt == max_attempts - 1:
                    raise RuntimeError(f"OpenRouter returned HTTP {error.status_code}.") from None
                logger.warning("OpenRouter HTTP %s; retrying", error.status_code)
            await asyncio.sleep(0.5 * (attempt + 1))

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
            raise RuntimeError('AI provider truncated the response (finish_reason=length).')
        content = (
            response.choices[0]
            .message
            .content
        )

        if not content:
            raise RuntimeError(
                "OpenRouter returned an empty sales reply."
            )


        try:
            reply = SalesReply.model_validate_json(
                content
            )

        except Exception as error:
            raise RuntimeError(
                "OpenRouter returned an invalid structured sales reply."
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
    ) -> AIStructuredResult[T]:

        response = (
            await self._create_completion(
                max_attempts=2,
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
            raise RuntimeError('AI provider truncated the response (finish_reason=length).')
        content = (
            response.choices[0]
            .message
            .content
        )

        if not content:
            raise RuntimeError(
                "OpenRouter returned an "
                "empty structured response."
            )


        try:
            data = (
                response_model
                .model_validate_json(
                    content
                )
            )

        except Exception as error:
            raise RuntimeError(
                "OpenRouter returned an invalid "
                "structured response."
            ) from error


        return AIStructuredResult(
            data=data,
            model=response.model or self.model,
        )