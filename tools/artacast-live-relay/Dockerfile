# ArtaCast live relay — Node + ffmpeg. Put it behind TLS (wss://); see README.md.
FROM node:22-bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg ca-certificates && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --omit=dev
COPY server.mjs ticket.mjs encode.mjs selftest.mjs ./
USER node
ENV PORT=8790
EXPOSE 8790
CMD ["node", "server.mjs"]
