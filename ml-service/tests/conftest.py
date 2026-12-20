import sys
from pathlib import Path

import pytest

SERVICE = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(SERVICE))


@pytest.fixture(scope="session")
def client():
    from app import app
    return app.test_client()


@pytest.fixture(scope="session")
def runtime():
    from app import RUNTIME
    return RUNTIME
