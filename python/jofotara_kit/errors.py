class JofotaraError(ValueError):
    """Raised when an input cannot be turned into a safe invoice or request."""

    def __init__(self, field: str, message: str) -> None:
        super().__init__(f"{field}: {message}")
        self.field = field
