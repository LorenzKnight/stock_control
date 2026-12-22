import asyncio
import os

from openai import AsyncOpenAI

from .base import (
    AIProvider,
    AIProviderResult,
)
from ..schemas import SalesReply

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
            raise RuntimeError(
                "OPENAI_API_KEY is not configured."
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

        response = await self.client.responses.parse(
            model=self.model,
            instructions=instructions,
            input=user_input,
            text_format=SalesReply,
        )

        if getattr(response, 'status', None) == 'incomplete':
            raise RuntimeError('AI provider truncated the response (incomplete).')
        reply = response.output_parsed

        if reply is None:
            raise RuntimeError(
                "OpenAI returned no structured sales reply."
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
            raise RuntimeError("OpenAI request timed out.")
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
        except (asyncio.TimeoutError, TimeoutError):
            raise RuntimeError("OpenAI request timed out.") from None

        if getattr(response, 'status', None) == 'incomplete':
            raise RuntimeError('AI provider truncated the response (incomplete).')
        data = response.output_parsed

        if data is None:
            raise RuntimeError(
                "OpenAI returned no "
                "structured response."
            )


        return AIStructuredResult(
            data=data,
            model=response.model or self.model,
        )