# Artacast live show

A fully automated, **audio-only** 15-minute unlisted YouTube interview. A host and a guest speak through the Gemini Live API. Three audience agents comment, ask, and thumbs-up in the ArtaQuest audience room (`CastQA`: `artacast/live/chat`, `artacast/live/ask`, `artacast/live/vote`). A CPU ffmpeg process draws the Artastyle frame — speaker cards, waveforms, captions, pace meters, the Q&A card, and an “AI voices” badge — and pushes **RTMPS** to YouTube.

There is no GPU and no video-generation model. The picture is `libx264` on the CPU.

This is not `tools/artacast-live-relay`. That process takes a browser WebM recording and re-encodes it. This one generates the episode.

## Personas

Fictional Bilkent students, in `personas.json`:

| Role | Name | Handle |
|---|---|---|
| Host | Emre Karahan, EEE High Honor | @emrekarahan |
| Guest | Selin Demirsoy, IAED Honor | @quester |
| Audience | Caner Yılmaz | @canerylmz |
| Audience | Duru Aksoy | @duruaksoy |
| Audience | Mert Özdemir | @mertozdemir |

The host says in the intro that the episode is an automated test and the voices are synthetic. Account emails and API tokens are **not** in this file. Each process reads `AQ_EMAIL` and `AQ_API_TOKEN` from its own env file.

## Secrets

Only from the environment or from mode-600 env files on the VM. Nothing in git is a credential. `.env.example` and `deploy/agent.env.example` are placeholders.

| File | Holds |
|---|---|
| `/etc/artacast/show.env` | `YOUTUBE_RTMPS_URL` (the stream key is inside this URL), `ROOM_KEY`, `PRIVACY_STATUS=unlisted` |
| `/etc/artacast/agents/host.env` | that account's `GEMINI_API_KEY`, `AQ_EMAIL`, `AQ_API_TOKEN` |
| `guest.env`, `canerylmz.env`, `duruaksoy.env`, `mertozdemir.env` | the same three values, each from its own Google project |

Create one Google AI Studio project named `artacast` under each of the five accounts and put that project's key in that account's env file. Quota is per project.

The stream-key URL is passed only to the compositor. The other processes do not receive `YOUTUBE_RTMPS_URL`.

## Models

Checked against the Gemini API model list on 10 December 2026:

- Live speech defaults to `gemini-3.8-live`. That id is current. `gemini-4-live` is newer; this show stays on 3.8 because that is the model the approved package names and it still exists.
- Audience decisions default to `gemini-3.5-flash-lite`. `gemini-2.5-flash` is deprecated and is not used.

Override with `GEMINI_LIVE_MODEL` / `GEMINI_TEXT_MODEL` only if you have checked the id in the current docs.

## What the picture does

- 1280×720, 30 fps, H.264 High, 1500 kbit/s CBR, AAC 160 kbit/s, 48 kHz, loudness target −14 LUFS / −1 dBTP.
- Host card in Yang orange, guest card in Yin blue, on a `#101014` plate. Waveforms sit on the active card.
- After the one-minute intro the compositor leaves the split and follows the speaker. It cuts to the guest only after about **2.5 s** of host silence, **400 ms** of guest speech, and a **1.5 s** hold, then eases over **700 ms** (cosine). The same rule cuts back to the host.
- Pace meter: standard deviation of the recent words-per-minute window. 29–39 is `ENGAGING`; below is `FLAT`; above is `VARIED`.
- Audience agents post only while `PRIVACY_STATUS=unlisted`.

## Deploy on an Ubuntu Azure VM

The unit restarts on exit (`Restart=always`), including after the 15-minute clock stops the episode, so the show keeps cycling until you stop the service.

```bash
sudo apt-get update
sudo apt-get install -y ffmpeg python3-venv python3-dev fonts-dejavu-core
# ffmpeg here must include the zmq and drawtext filters (Ubuntu's ffmpeg package does).

sudo useradd --system --create-home --home-dir /var/lib/artacast --shell /usr/sbin/nologin artacast
sudo mkdir -p /opt/artacast/assets/fonts /etc/artacast/agents /var/lib/artacast/tokens
sudo rsync -a --exclude venv --exclude __pycache__ tools/artacast-live-show/ /opt/artacast/
sudo python3 -m venv /opt/artacast/venv
sudo /opt/artacast/venv/bin/pip install -r /opt/artacast/requirements.txt

# OFL fonts the cards name. DejaVu is a fallback if these downloads are blocked.
sudo curl -fsSL -o /opt/artacast/assets/fonts/Montserrat-Bold.ttf \
  https://github.com/JulietaUla/Montserrat/raw/master/fonts/ttf/Montserrat-Bold.ttf
sudo curl -fsSL -o /opt/artacast/assets/fonts/Inter-Medium.ttf \
  https://github.com/rsms/inter/raw/master/docs/font-files/Inter-Medium.otf

sudo cp /opt/artacast/personas.json /etc/artacast/personas.json
sudo cp /opt/artacast/.env.example /etc/artacast/show.env
sudo cp /opt/artacast/deploy/agent.env.example /etc/artacast/agents/host.env
# Repeat for guest, canerylmz, duruaksoy, mertozdemir. Then edit each file.
sudo chmod 600 /etc/artacast/show.env /etc/artacast/agents/*.env
sudo chown -R artacast:artacast /opt/artacast /etc/artacast /var/lib/artacast

sudo cp /opt/artacast/deploy/artacast-live-show.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now artacast-live-show.service
journalctl -u artacast-live-show -f
```

`ROOM_KEY` is the episode's audience-room key (the path segment of `/artacast/live/<key>/`). Each audience account needs an ArtaQuest API token whose scopes include `write`, minted from that account while signed in. The plugin allows those tokens to call the three room routes.

Stop the loop with `sudo systemctl disable --now artacast-live-show.service`.

## Check it locally

```bash
cd tools/artacast-live-show
python3 test_show.py
```

That loads the personas, checks the switch timing and the CPU-only ffmpeg graph, and (when ffmpeg is installed) renders one second of the frame to a file. It does not call Gemini or YouTube.
