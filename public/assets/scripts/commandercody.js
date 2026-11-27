(() => {
  const toast = document.getElementById('toast');
  const sound = document.getElementById('soundFeedback');
  const timer = document.getElementById('sessionRemaining');
  const forms = [...document.querySelectorAll('.js-command-form')];
  const buttons = forms.map(f => f.querySelector('button'));
  const originalDisabled = buttons.map(b => b.disabled);
  let busy = false, expired = false, toastTimeout, audio;
  let deadline = timer ? Date.now() + Number(timer.dataset.seconds) * 1000 : 0;
  function showToast(message, ok) {
    clearTimeout(toastTimeout);
    toast.textContent = message;
    toast.className = ok ? 'success' : 'error';
    toastTimeout = setTimeout(() => { toast.classList.add('hidden'); }, ok ? 2600 : 5000);
  }
  try { if (sound) sound.checked = localStorage.getItem('cody-sound') === '1'; } catch (_) {}
  sound?.addEventListener('change', () => {
    try { localStorage.setItem('cody-sound', sound.checked ? '1' : '0'); } catch (_) {}
    if (sound.checked) { unlockAudio(); tone('tap'); }
  });
  function unlockAudio() {
    if (!sound?.checked) return;
    try {
      const Context = window.AudioContext || window.webkitAudioContext;
      if (!Context) return;
      audio ||= new Context();
      if (audio.state !== 'running') audio.resume().catch(() => {});
    } catch (_) {}
  }
  function tone(kind) {
    if (!sound?.checked || !audio) return;
    try {
      const notes = kind === 'success' ? [660,880] : kind === 'error' ? [220,160] : [420];
      notes.forEach((freq,i) => {
        const start = audio.currentTime + i * .075;
        const osc = audio.createOscillator(), gain = audio.createGain();
        osc.type = 'sine'; osc.frequency.value = freq;
        gain.gain.setValueAtTime(.0001,start);
        gain.gain.exponentialRampToValueAtTime(.045,start+.008);
        gain.gain.exponentialRampToValueAtTime(.0001,start+.065);
        osc.connect(gain); gain.connect(audio.destination);
        osc.onended = () => { osc.disconnect(); gain.disconnect(); };
        osc.start(start); osc.stop(start+.07);
      });
    } catch (_) {}
  }
  function vibrate(pattern) {
    try { return typeof navigator.vibrate === 'function' && navigator.vibrate(pattern); }
    catch (_) { return false; }
  }
  function feedback(kind) {
    const pattern = kind === 'success' ? [35,45,35] : kind === 'error' ? [90] : [25];
    vibrate(pattern);
    tone(kind);
  }
  function updateButtons() {
    buttons.forEach((b,i) => b.disabled = originalDisabled[i] || busy || expired);
  }
  function tick() {
    if (!timer) return;
    const sec = Math.max(0, Math.ceil((deadline-Date.now())/1000));
    timer.textContent = `${Math.floor(sec/60)}:${String(sec%60).padStart(2,'0')} left`;
    if (!sec && !expired) {
      expired = true; updateButtons();
      // Do not interrupt an in-flight command; reload only once it completes.
      if (!busy) location.replace('/commandercody/');
    }
  }
  if (timer) { tick(); setInterval(tick, 1000); document.addEventListener('visibilitychange', tick); }
  forms.forEach(form => {
    form.addEventListener('submit', async event => {
      event.preventDefault();
      const button = form.querySelector('button');
      if (busy || expired || button.disabled) return;
      if (form.dataset.group === 'system' && !window.confirm(`${form.dataset.label} the remote computer?`)) return;
      // Submit follows an actual tap/click (or keyboard activation). No await before feedback.
      unlockAudio(); feedback('tap');
      const data = new FormData(form);
      busy = true; updateButtons();
      try {
        const response = await fetch(form.getAttribute('action') || '/commandercody/', {
          method:'POST', headers:{Accept:'application/json'}, body:data,
          credentials:'same-origin', cache:'no-store'
        });
        const result = await response.json();
        // Slim consumes each accepted CSRF pair. Update every form, including
        // Lock console, before allowing another deliberate submission.
        if (result.csrf) {
          for (const key of ['csrf_name', 'csrf_value']) {
            if (typeof result.csrf[key] === 'string') {
              document.querySelectorAll(`input[name="${key}"]`).forEach(el => el.value = result.csrf[key]);
            }
          }
        }
        // Authentication/configuration failures require a fresh page rather
        // than leaving controls enabled with unusable session credentials.
        if (result.reload_required) {
          buttons.forEach(b => b.disabled = true);
          originalDisabled.fill(true);
          result.message += ' Reload the console to continue.';
        }
        if (typeof result.post_token === 'string' && result.post_token) {
          document.querySelectorAll('input[name="post_token"]').forEach(el => el.value=result.post_token);
        }
        if (typeof result.session_remaining === 'number' && timer) {
          deadline = Math.min(deadline, Date.now()+result.session_remaining*1000);
          tick();
        }
        const ok = response.ok && result.ok === true;
        showToast(result.message || (ok ? 'Order queued.' : 'Order rejected.'),ok);
        feedback(ok ? 'success' : 'error');
        if (response.status === 401) expired = true;
      } catch (_) {
        showToast('Confirmation unavailable. Check order status before retrying.',false);
        feedback('error');
      } finally {
        busy = false; updateButtons();
        if (expired) location.replace('/commandercody/');
      }
    });
  });
})();
