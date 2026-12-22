from abc import ABC, abstractmethod
from dataclasses import dataclass

from ..schemas import SalesReply

from typing import (
    Generic,
    TypeVar,
)

from pydantic import BaseModel


@dataclass
class AIProviderResult:
    reply: SalesReply
    model: str


T = TypeVar(
    "T",
    bound=BaseModel,
)


@dataclass
class AIStructuredResult(
    Generic[T]
):
    data: T
    model: str


class AIProvider(ABC):

    @abstractmethod
    async def generate_reply(
        self,
        instructions: str,
        user_input: str,
    ) -> AIProviderResult:
        pass

    @abstractmethod
    async def generate_structured(
        self,
        instructions: str,
        user_input: str,
        response_model: type[T],
        timeout_seconds: float | None = None,
    ) -> AIStructuredResult[T]:
        """``timeout_seconds`` is one global budget for the whole call,
        retries included: attempts and backoff draw on it and never
        multiply it.  ``None`` keeps the provider's own bounded default.
        """
        pass