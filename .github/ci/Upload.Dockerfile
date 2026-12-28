FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979
RUN apt-get update && apt-get install -y --no-install-recommends \
    php8.4-cli php8.4-imagick python3 util-linux \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /lab
USER 65534:65534
CMD ["sh", "-c", "python3 -B -m unittest -v test_reference && python3 -B run.py && python3 -B reference_decoder.py --self-test"]
