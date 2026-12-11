(() => {
  const boot = window.AQUEST_BOOT || {};
  const mainEl = document.getElementById("aq-main");
  const headerAuthEl = document.getElementById("aq-header-auth");
  if (!mainEl || !headerAuthEl) return;

  let nonce = boot.nonce || "";
  let currentUser = boot.user || null;
  let refreshInFlight = null;

  const view = document.body.dataset.aqView || "artacast";
  const pace = boot.paceConfig || {
    wpmMean: 148,
    wpmGreenMin: 120,
    wpmGreenMax: 176,
    wpmSdMin: 29,
    wpmSdMax: 39,
  };

  function esc(str) {
    return String(str ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function safeUrl(url, fallback = "") {
    try {
      const parsed = new URL(String(url || ""), window.location.origin);
      if (parsed.protocol === "https:" || parsed.protocol === "http:") {
        return parsed.href;
      }
    } catch {
      // ignore invalid URL
    }
    return fallback;
  }

  async function refreshNonce() {
    if (refreshInFlight) return refreshInFlight;
    refreshInFlight = (async () => {
      try {
        const res = await fetch(`${boot.restUrl}/auth/nonce`, {
          credentials: "include",
          cache: "no-store",
        });
        if (!res.ok) return nonce;
        const data = await res.json();
        if (data?.nonce) nonce = data.nonce;
        if ("loggedIn" in data) currentUser = data.loggedIn ? data.user : null;
        return nonce;
      } catch {
        return nonce;
      } finally {
        refreshInFlight = null;
      }
    })();
    return refreshInFlight;
  }

  async function api(path, opts = {}, isRetry = false) {
    const headers = new Headers(opts.headers || {});
    if (nonce && !headers.has("X-WP-Nonce")) {
      headers.set("X-WP-Nonce", nonce);
    }
    if (opts.body && !headers.has("Content-Type")) {
      headers.set("Content-Type", "application/json");
    }

    const res = await fetch(`${boot.restUrl}${path}`, {
      ...opts,
      headers,
      credentials: "include",
      cache: "no-store",
    });

    if (!isRetry && (res.status === 403 || (res.status === 401 && currentUser))) {
      const cloned = await res.clone().json().catch(() => ({}));
      if (res.status === 401 || cloned?.code === "rest_cookie_invalid_nonce") {
        await refreshNonce();
        return api(path, opts, true);
      }
    }
    return res;
  }

  function formatMmSs(sec) {
    const clamped = Math.max(0, Math.floor(sec));
    const m = Math.floor(clamped / 60);
    const s = clamped % 60;
    return `${String(m).padStart(2, "0")}:${String(s).padStart(2, "0")}`;
  }

  function renderHeader(hideSignInLink = false) {
    if (currentUser) {
      const avatar = safeUrl(currentUser.avatarUrl, "");
      const imgHtml = avatar
        ? `<img src="${esc(avatar)}" alt="">`
        : "";
      headerAuthEl.innerHTML = `
        <span class="aq-avatar-chip">
          ${imgHtml}
          <span>${esc(currentUser.displayName)}</span>
        </span>
        <button type="button" class="aq-link-blue" id="aq-signout-btn">Sign out</button>
      `;
      document.getElementById("aq-signout-btn")?.addEventListener("click", async () => {
        const res = await api("/auth/sign-out", { method: "POST" });
        const data = await res.json().catch(() => ({}));
        if (data?.nonce) nonce = data.nonce;
        currentUser = null;
        window.location.href = safeUrl(boot.urls.home, "/artacast/");
      });
      return;
    }

    headerAuthEl.innerHTML = hideSignInLink
      ? ""
      : `<a class="aq-link-blue" href="${esc(safeUrl(boot.urls.signin, "/sign-in/"))}">Sign in</a>`;
  }

  function orbitHeader(eyebrow, h1, sub) {
    return `
      <div class="aq-orbit-wrap">
        <div class="aq-orbit-arc" aria-hidden="true"></div>
        <div class="aq-eyebrow">
          <span class="aq-purple-dot" aria-hidden="true"></span>
          <span>${esc(eyebrow)}</span>
        </div>
      </div>
      <h1 class="aq-h1">${esc(h1)}</h1>
      <p class="aq-sub">${esc(sub)}</p>
    `;
  }

  async function renderHome() {
    renderHeader(false);
    mainEl.innerHTML = `<div class="aq-card">Loading live show status…</div>`;
    let data = {};
    try {
      const res = await api("/cast/state");
      data = await res.json().catch(() => ({}));
    } catch {
      data = {};
    }

    const live = data.liveShow || {};
    const isLive = Boolean(live.active);
    const timerText = `${formatMmSs(live.elapsedSec || 0)} / 15:00 Episode`;
    const wpmVal = Number(live.wpmCurrent ?? pace.wpmMean);
    const sdVal = Number(live.wpmStd ?? 34);
    const inGreen = wpmVal >= pace.wpmGreenMin && wpmVal <= pace.wpmGreenMax;
    const inEngaging = sdVal >= pace.wpmSdMin && sdVal <= pace.wpmSdMax;

    mainEl.innerHTML = `
      ${orbitHeader(
        "ARTACAST LIVE",
        "Where Academic Stories Go Live",
        "Automated 15-minute audio-only live YouTube interview inside a 50-minute block."
      )}
      <div style="margin-bottom:28px;">
        <a class="aq-btn-primary" href="${esc(safeUrl(boot.urls.apply, "/apply/"))}">Apply to be a guest</a>
      </div>
      <section class="aq-card" aria-label="Live episode status">
        <div class="aq-eyebrow" style="margin-bottom:12px;">
          <span class="aq-purple-dot" aria-hidden="true"></span>
          <span>${esc(isLive ? "LIVE ON YOUTUBE" : "OFFLINE · NEXT BLOCK QUEUED")}</span>
        </div>
        <h2 style="margin:0 0 8px;font-family:'Montserrat',sans-serif;font-size:20px;">
          “${esc(live.topic || "Scheduled Audio-Only Episode")}”
        </h2>
        <p class="aq-sub" style="margin-bottom:12px;">
          ${esc(live.guestName || "Guest")} · ${esc(live.hostName || "Host")} · ${esc(timerText)}
        </p>
        <p class="aq-hint" style="margin-bottom:18px;">
          Pace meter: ${esc(wpmVal)} WPM (${inGreen ? "Green 120–176" : "Outside 120–176"}) · SD ${esc(sdVal)} WPM (${inEngaging ? "Engaging 29–39" : "Target 29–39"}) · Mean ${esc(pace.wpmMean)} WPM
        </p>
        ${
          isLive
            ? `<a class="aq-btn-blue-outline" href="${esc(safeUrl(live.roomUrl || (boot.urls && boot.urls.live), "/artacast/live/"))}">Join Live Q&amp;A</a>`
            : `<button type="button" class="aq-btn-muted-disabled" disabled aria-disabled="true">Live room opens when stream is active</button>`
        }
      </section>
      <div class="aq-grid-3">
        <div class="aq-mini-card">
          <h2>15-Min Episode</h2>
          <p>Focused audio-only conversation inside a 50-minute block.</p>
        </div>
        <div class="aq-mini-card">
          <h2>Gemini Live + CPU Relay</h2>
          <p>Audio-only voices streamed via CPU ffmpeg over RTMPS.</p>
        </div>
        <div class="aq-mini-card">
          <h2>Live Audience Q&amp;A</h2>
          <p>Sign in with a 6-digit code to participate during live shows.</p>
        </div>
      </div>
    `;
  }

  function renderApply() {
    renderHeader(false);
    if (!currentUser) {
      mainEl.innerHTML = `
        ${orbitHeader("GUEST APPLICATION", "Apply to be a guest", "Sign in first so your episode and session stay linked to your account.")}
        <div class="aq-card aq-card--narrow">
          <p class="aq-sub" style="margin-bottom:20px;">You need an ArtaQuest account to submit a guest application.</p>
          <a class="aq-btn-primary" href="${esc(safeUrl(boot.urls.signin, "/sign-in/"))}">Sign in with 6-digit code</a>
          <div style="margin-top:12px;">
            <a class="aq-link-blue" href="${esc(safeUrl(boot.urls.signup, "/sign-up/"))}">Create an account</a>
          </div>
        </div>
      `;
      return;
    }

    mainEl.innerHTML = `
      ${orbitHeader("GUEST APPLICATION", "Apply to be a guest", "15-minute live episode inside a 50-minute block.")}
      <form id="aq-apply-form" class="aq-card" novalidate>
        <div class="aq-field">
          <label class="aq-label" for="aq-topic">Episode topic</label>
          <input id="aq-topic" name="topic" class="aq-input" type="text" maxlength="120" required placeholder="What you want to talk about">
        </div>
        <div class="aq-field">
          <label class="aq-label" for="aq-role">Background focus</label>
          <input id="aq-role" name="roleFocus" class="aq-input" type="text" maxlength="80" placeholder="e.g. Research, Engineering, Writing">
        </div>
        <div class="aq-field">
          <label class="aq-label" for="aq-bio">Short bio</label>
          <textarea id="aq-bio" name="bio" class="aq-textarea" rows="3" maxlength="600" required placeholder="Your background, current work, and what you want to share."></textarea>
        </div>
        <button id="aq-apply-submit" class="aq-btn-primary" type="submit">Submit application</button>
        <div id="aq-apply-msg" aria-live="polite"></div>
      </form>
    `;

    const form = document.getElementById("aq-apply-form");
    const msg = document.getElementById("aq-apply-msg");
    form?.addEventListener("submit", async (e) => {
      e.preventDefault();
      msg.innerHTML = "";
      const topic = document.getElementById("aq-topic").value.trim();
      const roleFocus = document.getElementById("aq-role").value.trim();
      const bio = document.getElementById("aq-bio").value.trim();
      if (!topic || !bio) {
        msg.innerHTML = `<div class="aq-error">Please enter both an episode topic and a short bio.</div>`;
        return;
      }

      const btn = document.getElementById("aq-apply-submit");
      btn.disabled = true;
      btn.textContent = "Submitting…";

      try {
        const res = await api("/cast/apply", {
          method: "POST",
          body: JSON.stringify({ topic, roleFocus, bio }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          msg.innerHTML = `<div class="aq-error">${esc(data?.message || "Could not submit application.")}</div>`;
          return;
        }
        window.location.href = safeUrl(boot.urls.dashboard, "/guest-dashboard/");
      } catch {
        msg.innerHTML = `<div class="aq-error">Network error while submitting application.</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = "Submit application";
      }
    });
  }

  async function renderDashboard() {
    renderHeader(false);
    if (!currentUser) {
      mainEl.innerHTML = `
        ${orbitHeader("GUEST DASHBOARD", "Your Artacast Episode", "Sign in to view your scheduled 50-minute block and audio check.")}
        <div class="aq-card aq-card--narrow">
          <a class="aq-btn-primary" href="${esc(safeUrl(boot.urls.signin, "/sign-in/"))}">Sign in</a>
        </div>
      `;
      return;
    }

    let data = {};
    try {
      const res = await api("/cast/state");
      data = await res.json().catch(() => ({}));
    } catch {
      data = {};
    }

    const app = data.application;
    const live = data.liveShow || {};

    if (!app) {
      mainEl.innerHTML = `
        ${orbitHeader("GUEST DASHBOARD", "Your Artacast Episode", "No scheduled episode yet.")}
        <div class="aq-card aq-card--narrow">
          <p class="aq-sub" style="margin-bottom:20px;">Apply to be a guest to book a 50-minute block for your 15-minute episode.</p>
          <a class="aq-btn-primary" href="${esc(safeUrl(boot.urls.apply, "/apply/"))}">Apply to be a guest</a>
        </div>
      `;
      return;
    }

    const canEnter = Boolean(app.roomOpen);
    const enterLabel = canEnter ? "Enter live room" : "Enter live room · Opens 15 min before";

    mainEl.innerHTML = `
      ${orbitHeader("GUEST DASHBOARD", "Your Artacast Episode", "15-minute audio-only live episode inside a 50-minute block.")}
      <div class="aq-card">
        <div class="aq-eyebrow" style="margin-bottom:12px;">
          <span class="aq-purple-dot" aria-hidden="true"></span>
          <span>SCHEDULED</span>
        </div>
        <h2 style="margin:0 0 8px;font-family:'Montserrat',sans-serif;font-size:20px;">“${esc(app.topic)}”</h2>
        <p class="aq-sub" style="margin-bottom:18px;">${esc(app.slotWindow)}</p>
        <div style="margin-bottom:14px;">
          ${
            canEnter
              ? `<a class="aq-btn-blue-outline" href="${esc(safeUrl(boot.urls.home, "/artacast/"))}?room=guest">${esc(enterLabel)}</a>`
              : `<button type="button" class="aq-btn-muted-disabled" disabled aria-disabled="true">${esc(enterLabel)}</button>`
          }
        </div>
        <div>
          <button type="button" class="aq-btn-primary" id="aq-mic-test-btn">Test microphone</button>
        </div>
        <div id="aq-mic-status" class="aq-meter-bar" aria-live="polite">
          Audio-only format · Live pace: ${esc(live.wpmCurrent ?? pace.wpmMean)} WPM (green ${esc(pace.wpmGreenMin)}–${esc(pace.wpmGreenMax)}, engaging SD ${esc(pace.wpmSdMin)}–${esc(pace.wpmSdMax)}, mean ${esc(pace.wpmMean)}).
        </div>
      </div>
    `;

    document.getElementById("aq-mic-test-btn")?.addEventListener("click", async () => {
      const statusEl = document.getElementById("aq-mic-status");
      if (!navigator.mediaDevices?.getUserMedia) {
        statusEl.textContent = "Microphone API unavailable in this browser.";
        return;
      }
      try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true, video: false });
        stream.getTracks().forEach((t) => t.stop());
        statusEl.textContent = "Microphone check passed (audio-only, no camera requested).";
      } catch {
        statusEl.textContent = "Microphone permission was not granted. Check browser audio settings.";
      }
    });
  }

  function renderCodeStep({ email, mode, nextLabel, onVerified }) {
    renderHeader(true);
    let resendLeft = 45;

    mainEl.innerHTML = `
      ${orbitHeader("VERIFY CODE", "Enter your 6-digit code", `Sent to ${esc(email)}. Code expires in 10 minutes.`)}
      <form id="aq-otp-form" class="aq-card aq-card--narrow" novalidate>
        <label class="aq-label" style="text-align:center;" for="aq-otp-0">6-digit verification code</label>
        <div class="aq-otp-row" role="group" aria-label="6-digit code">
          ${[0, 1, 2, 3, 4, 5]
            .map(
              (idx) => `
            <input
              id="aq-otp-${idx}"
              class="aq-otp-cell ${idx === 0 ? "is-active" : ""}"
              type="text"
              inputmode="numeric"
              pattern="[0-9]*"
              maxlength="1"
              autocomplete="${idx === 0 ? "one-time-code" : "off"}"
              aria-label="Digit ${idx + 1}"
            >
          `
            )
            .join("")}
        </div>
        <div id="aq-resend-wrap" style="margin-bottom:18px;font-size:13.5px;color:var(--aq-muted);">
          Resend code in <span id="aq-resend-timer">0:45</span>
        </div>
        <button id="aq-otp-submit" class="aq-btn-primary" type="submit">${esc(nextLabel)}</button>
        <div style="margin-top:12px;">
          <button type="button" class="aq-link-blue" id="aq-back-email">Use a different email</button>
        </div>
        <div id="aq-otp-err" aria-live="polite"></div>
      </form>
    `;

    const cells = Array.from(document.querySelectorAll(".aq-otp-cell"));
    const form = document.getElementById("aq-otp-form");
    const errEl = document.getElementById("aq-otp-err");
    const submitBtn = document.getElementById("aq-otp-submit");

    const setActive = (idx) => {
      cells.forEach((c, i) => c.classList.toggle("is-active", i === idx));
    };

    const getCode = () => cells.map((c) => c.value.replace(/\D/g, "")).join("");

    const submitCode = async () => {
      const code = getCode();
      if (code.length !== 6) return;
      errEl.innerHTML = "";
      submitBtn.disabled = true;
      submitBtn.textContent = "Verifying…";

      try {
        const res = await api("/auth/verify-code", {
          method: "POST",
          body: JSON.stringify({ email, code, mode }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          errEl.innerHTML = `<div class="aq-error">${esc(data?.message || "Invalid code.")}</div>`;
          cells[0]?.focus();
          return;
        }
        if (data?.nonce) nonce = data.nonce;
        if (data?.user) currentUser = data.user;
        onVerified(data);
      } catch {
        errEl.innerHTML = `<div class="aq-error">Network error while verifying code.</div>`;
      } finally {
        submitBtn.disabled = false;
        submitBtn.textContent = nextLabel;
      }
    };

    cells.forEach((cell, idx) => {
      cell.addEventListener("focus", () => setActive(idx));
      cell.addEventListener("paste", (e) => {
        const pasted = (e.clipboardData?.getData("text") || "").replace(/\D/g, "").slice(0, 6);
        if (!pasted) return;
        e.preventDefault();
        pasted.split("").forEach((ch, i) => {
          if (cells[i]) cells[i].value = ch;
        });
        if (pasted.length === 6) {
          setActive(5);
          submitCode();
        } else {
          cells[pasted.length]?.focus();
        }
      });
      cell.addEventListener("input", () => {
        cell.value = cell.value.replace(/\D/g, "").slice(0, 1);
        if (cell.value && idx < 5) {
          cells[idx + 1]?.focus();
        }
        if (getCode().length === 6) {
          submitCode();
        }
      });
      cell.addEventListener("keydown", (e) => {
        if (e.key === "Backspace" && !cell.value && idx > 0) {
          cells[idx - 1]?.focus();
        }
      });
    });

    form?.addEventListener("submit", (e) => {
      e.preventDefault();
      if (getCode().length !== 6) {
        errEl.innerHTML = `<div class="aq-error">Enter all 6 digits.</div>`;
        return;
      }
      submitCode();
    });

    const timerInterval = window.setInterval(() => {
      resendLeft -= 1;
      const wrap = document.getElementById("aq-resend-wrap");
      if (!wrap) {
        window.clearInterval(timerInterval);
        return;
      }
      if (resendLeft > 0) {
        const tEl = document.getElementById("aq-resend-timer");
        if (tEl) tEl.textContent = `0:${String(resendLeft).padStart(2, "0")}`;
      } else {
        window.clearInterval(timerInterval);
        wrap.innerHTML = `<button type="button" class="aq-link-blue" id="aq-resend-btn">Resend 6-digit code</button>`;
        document.getElementById("aq-resend-btn")?.addEventListener("click", async () => {
          await api("/auth/send-code", {
            method: "POST",
            body: JSON.stringify({ email, mode, keepSignedIn: true }),
          }).catch(() => {});
          renderCodeStep({ email, mode, nextLabel, onVerified });
        });
      }
    }, 1000);

    document.getElementById("aq-back-email")?.addEventListener("click", () => {
      window.clearInterval(timerInterval);
      if (mode === "signup") renderSignUpEmail(email);
      else renderSignInEmail(email);
    });

    cells[0]?.focus();
  }

  function renderSignUpProfile(verifiedData) {
    renderHeader(true);
    const user = verifiedData?.user || currentUser || {};
    const defaultName = user.displayName || "Alex Name";
    const defaultHandle = user.suggestedHandle || user.handle || "@alex_name";

    const months = [
      "January", "February", "March", "April", "May", "June",
      "July", "August", "September", "October", "November", "December",
    ];
    const days = Array.from({ length: 31 }, (_, i) => i + 1);
    const currentYear = new Date().getFullYear();
    const years = Array.from({ length: 90 }, (_, i) => currentYear - 13 - i);

    const initMonth = 10; // October
    const initDay = 15;
    const initYear = years.includes(2002) ? 2002 : years[0];

    mainEl.innerHTML = `
      ${orbitHeader("STEP 3 OF 3 · PROFILE", "Complete your profile", "Keep me signed in is active for this device.")}
      <form id="aq-profile-form" class="aq-card aq-card--narrow" novalidate>
        <div class="aq-field">
          <label class="aq-label" for="aq-display-name">Display name</label>
          <input id="aq-display-name" class="aq-input" type="text" value="${esc(defaultName)}" required>
        </div>
        <div class="aq-field">
          <label class="aq-label" for="aq-handle">Handle</label>
          <input id="aq-handle" class="aq-input" type="text" value="${esc(defaultHandle)}" required>
          <div class="aq-hint">Suggested from your email; edit if you prefer another handle.</div>
        </div>
        <div class="aq-field">
          <span class="aq-label" id="aq-dob-label">Date of birth</span>
          <div class="aq-wheel-row" role="group" aria-labelledby="aq-dob-label">
            <select id="aq-dob-month" class="aq-select-wheel" aria-label="Birth month">
              ${months.map((m, idx) => `<option value="${idx + 1}" ${idx + 1 === initMonth ? "selected" : ""}>${esc(m)}</option>`).join("")}
            </select>
            <select id="aq-dob-day" class="aq-select-wheel" aria-label="Birth day">
              ${days.map((d) => `<option value="${d}" ${d === initDay ? "selected" : ""}>${esc(d)}</option>`).join("")}
            </select>
            <select id="aq-dob-year" class="aq-select-wheel" aria-label="Birth year">
              ${years.map((y) => `<option value="${y}" ${y === initYear ? "selected" : ""}>${esc(y)}</option>`).join("")}
            </select>
          </div>
          <div class="aq-hint">Private, never shown on your profile or live stream. Used only for age checks (13+).</div>
        </div>
        <button id="aq-profile-submit" class="aq-btn-primary" type="submit">Finish setup</button>
        <div id="aq-profile-err" aria-live="polite"></div>
      </form>
    `;

    document.getElementById("aq-profile-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errEl = document.getElementById("aq-profile-err");
      errEl.innerHTML = "";

      const displayName = document.getElementById("aq-display-name").value.trim();
      const handle = document.getElementById("aq-handle").value.trim();
      const mVal = String(document.getElementById("aq-dob-month").value).padStart(2, "0");
      const dVal = String(document.getElementById("aq-dob-day").value).padStart(2, "0");
      const yVal = String(document.getElementById("aq-dob-year").value);
      const dob = `${yVal}-${mVal}-${dVal}`;

      const btn = document.getElementById("aq-profile-submit");
      btn.disabled = true;
      btn.textContent = "Saving…";

      try {
        const res = await api("/auth/complete-profile", {
          method: "POST",
          body: JSON.stringify({ displayName, handle, dob }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          errEl.innerHTML = `<div class="aq-error">${esc(data?.message || "Check your profile details.")}</div>`;
          return;
        }
        if (data?.user) currentUser = data.user;
        window.location.href = safeUrl(boot.urls.dashboard, "/guest-dashboard/");
      } catch {
        errEl.innerHTML = `<div class="aq-error">Network error while saving profile.</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = "Finish setup";
      }
    });
  }

  function renderSignUpEmail(prefillEmail = "") {
    renderHeader(false);
    mainEl.innerHTML = `
      ${orbitHeader("STEP 1 OF 3 · SIGN UP", "Create your account", "Enter your email to receive a 6-digit code.")}
      <form id="aq-signup-email-form" class="aq-card aq-card--narrow" novalidate>
        <div class="aq-field">
          <label class="aq-label" for="aq-su-email">Email address</label>
          <input id="aq-su-email" class="aq-input" type="email" autocomplete="email" value="${esc(prefillEmail)}" placeholder="name@example.com" required>
        </div>
        <label class="aq-check-row">
          <input id="aq-su-keep" type="checkbox" checked>
          <span>Keep me signed in</span>
        </label>
        <button id="aq-su-submit" class="aq-btn-primary" type="submit">Send 6-digit code</button>
        <div style="margin-top:12px;">
          <a class="aq-link-blue" href="${esc(safeUrl(boot.urls.signin, "/sign-in/"))}">Already have an account? Sign in</a>
        </div>
        <div id="aq-su-err" aria-live="polite"></div>
      </form>
    `;

    document.getElementById("aq-signup-email-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errEl = document.getElementById("aq-su-err");
      errEl.innerHTML = "";
      const email = document.getElementById("aq-su-email").value.trim();
      const keepSignedIn = Boolean(document.getElementById("aq-su-keep")?.checked);
      if (!email) {
        errEl.innerHTML = `<div class="aq-error">Enter your email address.</div>`;
        return;
      }

      const btn = document.getElementById("aq-su-submit");
      btn.disabled = true;
      btn.textContent = "Sending code…";

      try {
        const res = await api("/auth/send-code", {
          method: "POST",
          body: JSON.stringify({ email, mode: "signup", keepSignedIn }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          errEl.innerHTML = `<div class="aq-error">${esc(data?.message || "Could not send code.")}</div>`;
          return;
        }
        renderCodeStep({
          email,
          mode: "signup",
          nextLabel: "Verify and continue",
          onVerified: (verifiedData) => renderSignUpProfile(verifiedData),
        });
      } catch {
        errEl.innerHTML = `<div class="aq-error">Network error while sending code.</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = "Send 6-digit code";
      }
    });
  }

  function renderSignInEmail(prefillEmail = "") {
    renderHeader(false);
    mainEl.innerHTML = `
      ${orbitHeader("STEP 1 OF 2 · SIGN IN", "Sign in to ArtaQuest", "We will email a 6-digit code to your inbox.")}
      <form id="aq-signin-email-form" class="aq-card aq-card--narrow" novalidate>
        <div class="aq-field">
          <label class="aq-label" for="aq-si-email">Email address</label>
          <input id="aq-si-email" class="aq-input" type="email" autocomplete="email" value="${esc(prefillEmail)}" placeholder="name@example.com" required>
        </div>
        <label class="aq-check-row">
          <input id="aq-si-keep" type="checkbox" checked>
          <span>Keep me signed in</span>
        </label>
        <button id="aq-si-submit" class="aq-btn-primary" type="submit">Send 6-digit code</button>
        <div style="margin-top:12px;">
          <a class="aq-link-blue" href="${esc(safeUrl(boot.urls.signup, "/sign-up/"))}">New to ArtaQuest? Create an account</a>
        </div>
        <div id="aq-si-err" aria-live="polite"></div>
      </form>
    `;

    document.getElementById("aq-signin-email-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errEl = document.getElementById("aq-si-err");
      errEl.innerHTML = "";
      const email = document.getElementById("aq-si-email").value.trim();
      const keepSignedIn = Boolean(document.getElementById("aq-si-keep")?.checked);
      if (!email) {
        errEl.innerHTML = `<div class="aq-error">Enter your email address.</div>`;
        return;
      }

      const btn = document.getElementById("aq-si-submit");
      btn.disabled = true;
      btn.textContent = "Sending code…";

      try {
        const res = await api("/auth/send-code", {
          method: "POST",
          body: JSON.stringify({ email, mode: "signin", keepSignedIn }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
          errEl.innerHTML = `<div class="aq-error">${esc(data?.message || "Could not send code.")}</div>`;
          return;
        }
        renderCodeStep({
          email,
          mode: "signin",
          nextLabel: "Sign in",
          onVerified: (verifiedData) => {
            if (verifiedData?.needsProfile) {
              renderSignUpProfile(verifiedData);
            } else {
              window.location.href = safeUrl(boot.urls.dashboard, "/guest-dashboard/");
            }
          },
        });
      } catch {
        errEl.innerHTML = `<div class="aq-error">Network error while sending code.</div>`;
      } finally {
        btn.disabled = false;
        btn.textContent = "Send 6-digit code";
      }
    });
  }

  switch (view) {
    case "apply":
      renderApply();
      break;
    case "guest-dashboard":
      renderDashboard();
      break;
    case "sign-up":
      renderSignUpEmail();
      break;
    case "sign-in":
      renderSignInEmail();
      break;
    default:
      renderHome();
      break;
  }
})();

