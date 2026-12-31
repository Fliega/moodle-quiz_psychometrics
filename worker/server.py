"""Web service around analyze.py.

POST /analyze takes the gzip file of the plugin and returns the results as JSON. GET /health answers without a token.

The service keeps nothing: the request stays in memory and is gone with the answer. Set PSYCHOMETRICS_TOKEN to a long random
text and enter the same text in the settings of the report. Without a token the service does not start.

Copyright 2026 Fliega (http://fliega.com), GNU GPL v3 or later.
"""

import asyncio
import hmac
import io
import os
import zlib
from concurrent.futures import ProcessPoolExecutor
from contextlib import asynccontextmanager

from fastapi import FastAPI, Header, HTTPException, Request
from fastapi.responses import JSONResponse

import analyze

TOKEN = os.environ.get("PSYCHOMETRICS_TOKEN", "")
MAX_BODY = int(os.environ.get("PSYCHOMETRICS_MAX_BODY", 100_000_000))
MAX_UNPACKED = int(os.environ.get("PSYCHOMETRICS_MAX_UNPACKED", 1_000_000_000))
WORKERS = int(os.environ.get("PSYCHOMETRICS_WORKERS", 2))


def unpack(body):
    """Unpacks gzip up to a limit, so that a small file cannot fill the memory."""
    unpacker = zlib.decompressobj(16 + zlib.MAX_WBITS)
    data = unpacker.decompress(body, MAX_UNPACKED)
    if unpacker.unconsumed_tail:
        raise analyze.BadRequest("request too large")
    return data


def work(body):
    """Runs in a process of its own, because the calculation would block the server."""
    try:
        return 200, analyze.analyse(io.BytesIO(unpack(body)))
    except (analyze.BadRequest, zlib.error) as error:
        return 422, {"error": str(error)}


@asynccontextmanager
async def lifespan(app):
    """Starts and stops the processes."""
    if len(TOKEN) < 16:
        raise RuntimeError("PSYCHOMETRICS_TOKEN must have at least 16 characters")
    with ProcessPoolExecutor(WORKERS) as pool:
        app.state.pool = pool
        yield


app = FastAPI(title="Psychometrics worker", lifespan=lifespan, docs_url=None, redoc_url=None, openapi_url=None)


@app.get("/health")
async def health():
    """For load balancers."""
    return {"status": "ok", "version": analyze.VERSION}


@app.post("/analyze")
async def run(request: Request, authorization: str = Header(default="")):
    """Calculates one quiz."""
    if not hmac.compare_digest(authorization.encode(), f"Bearer {TOKEN}".encode()):
        raise HTTPException(401, "wrong token")
    body = bytearray()
    async for chunk in request.stream():
        body += chunk
        if len(body) > MAX_BODY:
            raise HTTPException(413, "request too large")
    status, result = await asyncio.get_running_loop().run_in_executor(app.state.pool, work, bytes(body))
    return JSONResponse(result, status_code=status)
