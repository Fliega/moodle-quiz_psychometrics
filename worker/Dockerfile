# Copyright 2026 Fliega (http://fliega.com). GNU GPL v3 or later.
#
# Statistics worker of the Moodle quiz report "Psychometrics".
#
#   docker build -t psychometrics-worker .
#   docker run -d -p 8000:8000 -e PSYCHOMETRICS_TOKEN=<long random text> psychometrics-worker
#
# Put a web server with https in front of it. The container needs no access to Moodle and no storage.
FROM python:3.13-slim

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 OPENBLAS_NUM_THREADS=2
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY analyze.py server.py ./
USER nobody
EXPOSE 8000
HEALTHCHECK CMD ["python", "-c", "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8000/health')"]
CMD ["uvicorn", "server:app", "--host", "0.0.0.0", "--port", "8000"]
