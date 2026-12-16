# ArtaCast live relay — Node + ffmpeg + optional streaming ASR worker + CPU-only DeepFilterNet3. Put it behind TLS (wss://); see README.md.
FROM node:22-bookworm-slim
ARG INSTALL_DF3=1
# git is required because DeepFilterNet's init_df invokes `git` to read a commit hash
# and raises FileNotFoundError if the binary is absent.
RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg python3 python3-pip ca-certificates git \
  && pip3 install --no-cache-dir --break-system-packages faster-whisper "numpy<2" matplotlib \
  && if [ "$INSTALL_DF3" = "1" ]; then \
       pip3 install --no-cache-dir --break-system-packages \
         --extra-index-url https://download.pytorch.org/whl/cpu \
         torch==2.2.2+cpu torchaudio==2.2.2+cpu deepfilternet==0.5.6; \
     fi \
  && rm -rf /var/lib/apt/lists/* \
  && mkdir -p /var/lib/artacast-relay/finish /app/models/DeepFilterNet3 \
  && chown -R node:node /var/lib/artacast-relay /app
WORKDIR /app
ENV HF_HOME=/app/models \
    DF3_MODEL_DIR=/app/models/DeepFilterNet3 \
    OMP_NUM_THREADS=1 \
    MKL_NUM_THREADS=1 \
    OPENBLAS_NUM_THREADS=1
RUN python3 -c "from faster_whisper import WhisperModel; WhisperModel('base', device='cpu', compute_type='int8')" \
  && if [ "$INSTALL_DF3" = "1" ]; then \
       python3 -c "import hashlib, os, shutil; from df.enhance import init_df; from df.utils import get_cache_dir; init_df(model_base_dir='DeepFilterNet3', post_filter=False, log_level='ERROR'); src = os.path.join(get_cache_dir(), 'DeepFilterNet3'); shutil.copytree(src, '/app/models/DeepFilterNet3', dirs_exist_ok=True); lines = []; [lines.append(hashlib.sha256(open(os.path.join(r, f), 'rb').read()).hexdigest() + '  ' + os.path.relpath(os.path.join(r, f), '/app/models/DeepFilterNet3')) for r, _, fs in os.walk('/app/models/DeepFilterNet3') for f in sorted(fs) if f != 'model.sha256']; open('/app/models/DeepFilterNet3/model.sha256', 'w').write('\n'.join(sorted(lines)) + '\n')"; \
     fi \
  && chown -R node:node /app
COPY package.json package-lock.json ./
RUN npm ci --omit=dev
COPY server.mjs ticket.mjs encode.mjs selftest.mjs wpm.mjs wpm-constants.json neonCStats.mjs neonCOverlayGenerator.mjs asr_worker.py finish-job.mjs artacast-finish.py finish-config.json ./
COPY audio-ingest.mjs audio-mixer.mjs audio_enhancer_worker.py bench-audio.mjs bench.mjs ./
USER node
ENV PORT=8790
EXPOSE 8790
CMD ["node", "server.mjs"]
