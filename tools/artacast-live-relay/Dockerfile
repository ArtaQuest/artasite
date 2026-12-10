# ArtaCast live relay — Node + ffmpeg + optional streaming ASR worker. Put it behind TLS (wss://); see README.md.
FROM node:22-bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg python3 python3-pip ca-certificates \
  && pip3 install --no-cache-dir --break-system-packages faster-whisper numpy \
  && rm -rf /var/lib/apt/lists/*
WORKDIR /app
ENV HF_HOME=/app/models
RUN python3 -c "from faster_whisper import WhisperModel; WhisperModel('base', device='cpu', compute_type='int8')" \
  && chown -R node:node /app
COPY package.json package-lock.json ./
RUN npm ci --omit=dev
COPY server.mjs ticket.mjs encode.mjs selftest.mjs wpm.mjs neonCStats.mjs neonCOverlayGenerator.mjs asr_worker.py ./
USER node
ENV PORT=8790
EXPOSE 8790
CMD ["node", "server.mjs"]
