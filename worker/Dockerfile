# ---- Stage 1: build a virtual environment with all Python libraries ----
FROM debian:13-slim AS build
RUN apt-get update && apt-get install -y --no-install-recommends python3-venv \
    && python3 -m venv /venv \
    && /venv/bin/pip install --no-cache-dir --upgrade pip
COPY requirements.txt .
RUN /venv/bin/pip install --no-cache-dir -r requirements.txt

# ---- Stage 2: Distroless runtime: no shell, no package manager, runs as non-root ----
FROM gcr.io/distroless/python3-debian13:nonroot
COPY --from=build /venv /venv
WORKDIR /app
COPY worker.py .
ENV PYTHONUNBUFFERED=1
ENTRYPOINT ["/venv/bin/python3", "worker.py"]