import asyncio
import os

from openai import APIConnectionError, APIStatusError, APITimeoutError, AsyncOpenAI

from .base import (
    AIProvider,
    AIProviderResult,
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

from .base import (
    AIProvider,
    AIProviderResult,
    AIStructuredResult,
    T,
)


class OpenAIProvider(AIProvider):

    def __init__(self) -> None:
        self.model = os.getenv(
            "OPENAI_MODEL",
            "gpt-6-luna",
        )

        api_key = os.getenv(
            "OPENAI_API_KEY",
            "",
        ).strip()

        if api_key == "":
            raise AgentFailure(
                "OPENAI_API_KEY is not configured.",
                PROVIDER_AUTH_CONFIG,
            )

        # Bounded per-request timeout and no SDK-internal retries:
        # retry/timeout multiplication must stay under caller budgets
        # (the SDK defaults are ~600s with 2 retries).
        self.client = AsyncOpenAI(
            api_key=api_key,
            timeout=25.0,
            max_retries=0,
        )


    async def generate_reply(
        self,
        instructions: str,
        user_input: str,
    ) -> AIProviderResult:

        try:
            response = await self.client.responses.parse(
                model=self.model,
                instructions=instructions,
                input=user_input,
                text_format=SalesReply,
            )
        except APIStatusError as error:
            raise AgentFailure(
                f"OpenAI returned HTTP {error.status_code}.",
                category_for_http_status(error.status_code),
                error.status_code,
            ) from None
        except APITimeoutError:
            raise AgentFailure(
                "OpenAI request timed out.", PROVIDER_TIMEOUT
            ) from None
        except APIConnectionError:
            raise AgentFailure(
                "OpenAI request failed.", PROVIDER_SERVICE_FAILURE
            ) from None

        if getattr(response, 'status', None) == 'incomplete':
            raise AgentFailure('AI provider truncated the response (incomplete).', INVALID_STRUCTURED_RESPONSE)
        reply = response.output_parsed

        if reply is None:
            raise AgentFailure(
                "OpenAI returned no structured sales reply.",
                INVALID_STRUCTURED_RESPONSE,
            )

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
        budget = 25.0 if timeout_seconds is None else timeout_seconds
        if budget <= 0:
            raise AgentFailure("OpenAI request timed out.", PROVIDER_TIMEOUT)
        try:
            response = await asyncio.wait_for(
                self.client.responses.parse(
                    model=self.model,
                    instructions=instructions,
                    input=user_input,
                    text_format=response_model,
                    timeout=budget,
                ),
                timeout=budget,
            )
        except (asyncio.TimeoutError, TimeoutError, APITimeoutError):
            raise AgentFailure("OpenAI request timed out.", PROVIDER_TIMEOUT) from None
        except APIStatusError as error:
            raise AgentFailure(
                f"OpenAI returned HTTP {error.status_code}.",
                category_for_http_status(error.status_code),
                error.status_code,
            ) from None
        except APIConnectionError:
            raise AgentFailure(
                "OpenAI request failed.", PROVIDER_SERVICE_FAILURE
            ) from None

        if getattr(response, 'status', None) == 'incomplete':
            raise AgentFailure('AI provider truncated the response (incomplete).', INVALID_STRUCTURED_RESPONSE)
        data = response.output_parsed

        if data is None:
            raise AgentFailure(
                "OpenAI returned no "
                "structured response.",
                INVALID_STRUCTURED_RESPONSE,
            )


        return AIStructuredResult(
            data=data,
            model=response.model or self.model,
        )