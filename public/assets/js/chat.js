/* API paths — نسبی پایدار از /chatbot/public/ */
const API_CHAT = '../api/chat.php';
const API_KB = '../api/knowledge.php';
const API_FIELDS = '../api/fields.php';
const API_HIST = '../api/history.php';
const API_PROJ = '../api/projects.php';
const API_SETTINGS = '../api/settings.php';
window.CHATBOT_API_BASE = '../api';
window.API_CHAT = API_CHAT;
window.API_KB = API_KB;
window.API_FIELDS = API_FIELDS;
window.API_HIST = API_HIST;
window.API_PROJ = API_PROJ;
window.API_SETTINGS = API_SETTINGS;

const state = {
  history: [],
  stage: localStorage.getItem('cb_stage') || '',
  settings: {
    systemPrompt: localStorage.getItem('cb_systemPrompt') || '',
    temperature: parseFloat(localStorage.getItem('cb_temperature') || '0.7'),
    maxTokens: parseInt(localStorage.getItem('cb_maxTokens') || '2048', 10),
    coreApiKey: localStorage.getItem('cb_coreApiKey') || '',
    useStream: localStorage.getItem('cb_useStream') === '1',
    autoStage: localStorage.getItem('cb_autoStage') !== '0',
    forcedStage: localStorage.getItem('cb_forcedStage') || '',
    humanTyping: localStorage.getItem('cb_humanTyping') !== '0',
    typingSpeed: localStorage.getItem('cb_typingSpeed') || 'medium',
    typingDelay: parseInt(localStorage.getItem('cb_typingDelay') || '600', 10),
  },
  isSending: false,
  currentChunkId: null,
  histPage: 1,
  histTotalPages: 1,
  sessionId: localStorage.getItem('cb_sessionId') || ('web-' + Math.random().toString(36).slice(2, 10)),
  activeProjectId: localStorage.getItem('cb_activeProjectId') || 'default',
  projectsCache: [],
  kbScopeId: localStorage.getItem('cb_kbScopeId') || 'default',
};
localStorage.setItem('cb_sessionId', state.sessionId);

const $messages = document.getElementById('messages');
const $input = document.getElementById('input');
const $btnSend = document.getElementById('btnSend');
const $status = document.getElementById('status');
const $tokenInfo = document.getElementById('tokenInfo');
const $stagePill = document.getElementById('stagePill');
const $chunkPill = document.getElementById('chunkPill');

function authHeaders() {
  const h = { 'Content-Type': 'application/json' };
  if (state.settings.coreApiKey) h['Authorization'] = 'Bearer ' + state.settings.coreApiKey;
  return h;
}
/** کلید ارسال برای چت: پروژه فعال یا کلید اصلی */
function chatAuthHeaders() {
  const h = { 'Content-Type': 'application/json' };
  let key = state.settings.coreApiKey;
  if (state.activeProjectId && state.activeProjectId !== 'default') {
    const p = (state.projectsCache || []).find((x) => x.id === state.activeProjectId && x.active);
    if (p && p.api_key) key = p.api_key;
  }
  if (key) h['Authorization'] = 'Bearer ' + key;
  return h;
}
function requireKey() {
  if (!state.settings.coreApiKey) {
    alert('ابتدا از بخش تنظیمات، کلید اصلی هسته را وارد و ذخیره کنید.');
    switchView('settings');
    return false;
  }
  return true;
}
function setStatus(t) { if ($status) $status.textContent = t; }
function escapeHtml(s) {
  return String(s)
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function appendMessage(role, content, meta = '') {
  const div = document.createElement('div');
  div.className = 'message ' + role;
  div.innerHTML = '<div><div class="bubble"></div>' + (meta ? '<div class="meta"></div>' : '') + '</div>';
  div.querySelector('.bubble').textContent = content;
  if (meta) div.querySelector('.meta').textContent = meta;
  $messages.appendChild(div);
  $messages.scrollTop = $messages.scrollHeight;
  return div;
}
function typingIntervalMs() {
  const s = state.settings.typingSpeed || 'medium';
  if (s === 'slow') return 38;
  if (s === 'fast') return 12;
  return 22;
}
function sleep(ms) { return new Promise((r) => setTimeout(r, ms)); }
async function typeAssistantReply(fullText, meta = '') {
  const div = document.createElement('div');
  div.className = 'message assistant';
  div.innerHTML = '<div><div class="bubble"></div>' + (meta ? '<div class="meta"></div>' : '') + '</div>';
  const bubble = div.querySelector('.bubble');
  bubble.textContent = '';
  if (meta) div.querySelector('.meta').textContent = meta;
  $messages.appendChild(div);
  $messages.scrollTop = $messages.scrollHeight;
  const delayBefore = Math.max(0, state.settings.typingDelay || 0);
  if (delayBefore > 0) await sleep(delayBefore);
  const base = typingIntervalMs();
  const text = String(fullText || '');
  let i = 0;
  while (i < text.length) {
    const chunkSize = (text[i] === ' ' || text[i] === '\n') ? 1 : (Math.random() < 0.25 ? 2 : 1);
    bubble.textContent = text.slice(0, i + chunkSize);
    i += chunkSize;
    $messages.scrollTop = $messages.scrollHeight;
    let wait = base + Math.floor(Math.random() * 12);
    const ch = text[i - 1];
    if (ch === '.' || ch === '!' || ch === '?' || ch === '؟') wait += 180;
    if (ch === '\n') wait += 100;
    if (ch === '،' || ch === ',') wait += 60;
    await sleep(wait);
  }
  return div;
}
function appendTyping() {
  const div = document.createElement('div');
  div.className = 'message assistant';
  div.id = 'typingIndicator';
  div.innerHTML = '<div class="bubble"><div class="typing"><span></span><span></span><span></span></div></div>';
  $messages.appendChild(div);
  $messages.scrollTop = $messages.scrollHeight;
}
function removeTyping() { document.getElementById('typingIndicator')?.remove(); }

function switchView(name) {
  document.querySelectorAll('.view').forEach((v) => v.classList.add('hidden'));
  document.getElementById('view-' + name)?.classList.remove('hidden');
  document.querySelectorAll('.nav-item').forEach((n) => n.classList.toggle('active', n.dataset.view === name));
  const titles = {
    chat: ['گفتگو', 'مشاور فروش هوشمند'],
    history: ['تاریخچه', 'مرور گفتگوهای قبلی'],
    knowledge: ['محتوا', 'دانش و اسکریپت فعال'],
    projects: ['پروژه‌ها و کلیدها', 'برای هر اپ یک کلید و منبع دانش جدا'],
    settings: ['تنظیمات', 'کلیدها و تنظیمات سرور'],
  };
  const t = titles[name] || titles.chat;
  document.getElementById('viewTitle').textContent = t[0];
  document.getElementById('viewLead').textContent = t[1];
  if (name === 'knowledge') {
    (async () => {
      try {
        if (!(state.projectsCache || []).length && state.settings.coreApiKey) {
          await loadProjects();
        }
      } catch (_) {}
      refreshKbScopeSelect();
      // تب پیش‌فرض فیلدهاست
      try { await loadFieldsDoc(); } catch (_) {}
      try { await loadChunkList(); } catch (_) {}
    })();
  }
  if (name === 'history') loadHistory();
  if (name === 'projects') loadProjects();
  if (name === 'settings') loadServerSettings();
}
document.querySelectorAll('.nav-item[data-view]').forEach((btn) => {
  btn.addEventListener('click', () => switchView(btn.dataset.view));
});

async function sendMessage() {
  const text = $input.value.trim();
  if (!text || state.isSending) return;
  if (!requireKey()) return;
  state.isSending = true;
  $btnSend.disabled = true;
  $input.value = '';
  appendMessage('user', text);
  state.history.push({ role: 'user', content: text });
  appendTyping();
  setStatus('در حال دریافت…');

  const payload = {
    message: text,
    history: state.history.slice(0, -1),
    system_prompt: state.settings.systemPrompt || undefined,
    temperature: state.settings.temperature,
    max_tokens: state.settings.maxTokens,
    stream: false,
    use_knowledge: true,
    auto_stage: state.settings.autoStage,
    session_id: state.sessionId,
  };
  if (!state.settings.autoStage && state.settings.forcedStage) {
    payload.stage = state.settings.forcedStage;
    payload.auto_stage = false;
  } else if (state.stage) {
    payload.stage = state.stage;
  }

  try {
    const res = await fetch(API_CHAT, { method: 'POST', headers: chatAuthHeaders(), body: JSON.stringify(payload) });
    let data = {};
    const rawText = await res.text();
    try {
      data = rawText ? JSON.parse(rawText) : {};
    } catch (_) {
      const tip = String(rawText || '').slice(0, 180);
      throw new Error('پاسخ غیر JSON از سرور (HTTP ' + res.status + ') URL=' + API_CHAT + (tip ? (' | ' + tip) : ''));
    }
    removeTyping();
    if (!res.ok || data.success === false) throw new Error(data.error || ('HTTP ' + res.status));
    const reply = data.reply || '';
    let meta = '';
    if (data.stage_title || data.stage) meta += 'مرحله: ' + (data.stage_title || data.stage);
    if (data.used_chunks?.length) meta += (meta ? ' | ' : '') + 'چانک: ' + data.used_chunks.join(', ');
    if (data.usage) meta += (meta ? ' | ' : '') + 'توکن: ' + data.usage.total_tokens;
    if (state.settings.humanTyping) await typeAssistantReply(reply, meta);
    else appendMessage('assistant', reply, meta);
    state.history.push({ role: 'assistant', content: reply });
    if (data.next_stage) { state.stage = data.next_stage; localStorage.setItem('cb_stage', state.stage); }
    else if (data.stage) { state.stage = data.stage; localStorage.setItem('cb_stage', state.stage); }
    $stagePill.textContent = 'مرحله: ' + (data.stage_title || data.stage || '—');
    $chunkPill.textContent = 'چانک: ' + ((data.used_chunks || []).join(', ') || '—');
    if (data.usage) $tokenInfo.textContent = 'ورودی ' + data.usage.prompt_tokens + ' · خروجی ' + data.usage.completion_tokens;
    setStatus('آماده');
  } catch (err) {
    removeTyping();
    appendMessage('system', 'خطا: ' + (err.message || err));
    setStatus('خطا');
  } finally {
    state.isSending = false;
    $btnSend.disabled = false;
    $input.focus();
  }
}
$btnSend.addEventListener('click', sendMessage);
$input.addEventListener('keydown', (e) => {
  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage(); }
});
document.getElementById('btnClear')?.addEventListener('click', () => {
  if (!confirm('گفتگوی فعلی پاک شود؟')) return;
  state.history = [];
  state.stage = '';
  localStorage.removeItem('cb_stage');
  $messages.innerHTML = '<div class="message system"><div class="bubble">گفتگوی فعلی پاک شد.</div></div>';
  $stagePill.textContent = 'مرحله: —';
  $chunkPill.textContent = 'چانک: —';
  $tokenInfo.textContent = '';
});

/* ===== Settings ===== */
function setSettingsStatus(msg, err) {
  const el = document.getElementById('settingsStatus');
  if (!el) return;
  el.textContent = msg || '';
  el.style.color = err ? 'var(--danger)' : 'var(--muted)';
}
function loadSettingsForm() {
  document.getElementById('systemPrompt').value = state.settings.systemPrompt;
  document.getElementById('temperature').value = state.settings.temperature;
  document.getElementById('maxTokens').value = state.settings.maxTokens;
  document.getElementById('useStream').checked = state.settings.useStream;
  document.getElementById('autoStage').checked = state.settings.autoStage;
  document.getElementById('forcedStage').value = state.settings.forcedStage;
  document.getElementById('humanTyping').checked = state.settings.humanTyping;
  document.getElementById('typingSpeed').value = state.settings.typingSpeed || 'medium';
  document.getElementById('typingDelay').value = state.settings.typingDelay ?? 600;
  document.getElementById('coreApiKey').value = state.settings.coreApiKey;
  loadServerSettings();
}
async function loadServerSettings() {
  const hint = document.getElementById('settingsBootstrapHint');
  try {
    const headers = {};
    if (state.settings.coreApiKey) headers['Authorization'] = 'Bearer ' + state.settings.coreApiKey;
    const res = await fetch(API_SETTINGS, { headers });
    const data = await res.json();
    if (!res.ok) {
      if (hint) hint.textContent = data.error || 'کلید اصلی را وارد کنید تا تنظیمات سرور خوانده شود.';
      return;
    }
    const s = data.settings || {};
    const gap = document.getElementById('gapgptApiKey');
    const base = document.getElementById('gapgptBaseUrl');
    const model = document.getElementById('defaultModel');
    if (gap) gap.value = s.gapgpt_api_key || '';
    if (base) base.value = s.gapgpt_base_url || 'https://api.gapapi.com/v1';
    if (model) model.value = s.default_model || 'gapgpt-qwen-3.5';
    if (s.core_api_key) {
      document.getElementById('coreApiKey').value = s.core_api_key;
      state.settings.coreApiKey = s.core_api_key;
      localStorage.setItem('cb_coreApiKey', s.core_api_key);
    }
    const rca = document.getElementById('requireCoreAuth');
    const he = document.getElementById('historyEnabled');
    if (rca) rca.checked = !!s.require_core_auth;
    if (he) he.checked = s.history_enabled !== false;
    if (s.default_temperature != null) document.getElementById('temperature').value = s.default_temperature;
    if (s.default_max_tokens != null) document.getElementById('maxTokens').value = s.default_max_tokens;
    if (hint) {
      hint.textContent = data.bootstrap
        ? 'راه‌اندازی اولیه: کلید GapGPT و کلید اصلی را وارد و ذخیره کنید.'
        : 'کلیدها از سرور خوانده شد. ذخیره = اعمال روی همه APIها.';
    }
    setSettingsStatus('تنظیمات سرور بارگذاری شد');
  } catch (e) {
    if (hint) hint.textContent = 'خطا در خواندن تنظیمات سرور';
    setSettingsStatus(String(e.message || e), true);
  }
}
async function saveSettings() {
  state.settings.systemPrompt = document.getElementById('systemPrompt').value.trim();
  state.settings.temperature = parseFloat(document.getElementById('temperature').value) || 0.7;
  state.settings.maxTokens = parseInt(document.getElementById('maxTokens').value, 10) || 2048;
  state.settings.useStream = document.getElementById('useStream').checked;
  state.settings.autoStage = document.getElementById('autoStage').checked;
  state.settings.forcedStage = document.getElementById('forcedStage').value;
  state.settings.humanTyping = document.getElementById('humanTyping').checked;
  state.settings.typingSpeed = document.getElementById('typingSpeed').value || 'medium';
  state.settings.typingDelay = parseInt(document.getElementById('typingDelay').value, 10) || 0;
  state.settings.coreApiKey = document.getElementById('coreApiKey').value.trim();
  Object.entries({
    cb_coreApiKey: state.settings.coreApiKey,
    cb_systemPrompt: state.settings.systemPrompt,
    cb_temperature: String(state.settings.temperature),
    cb_maxTokens: String(state.settings.maxTokens),
    cb_useStream: state.settings.useStream ? '1' : '0',
    cb_autoStage: state.settings.autoStage ? '1' : '0',
    cb_forcedStage: state.settings.forcedStage,
    cb_humanTyping: state.settings.humanTyping ? '1' : '0',
    cb_typingSpeed: state.settings.typingSpeed,
    cb_typingDelay: String(state.settings.typingDelay),
  }).forEach(([k, v]) => localStorage.setItem(k, v));

  const payload = {
    gapgpt_api_key: (document.getElementById('gapgptApiKey')?.value || '').trim(),
    gapgpt_base_url: (document.getElementById('gapgptBaseUrl')?.value || '').trim() || 'https://api.gapapi.com/v1',
    default_model: (document.getElementById('defaultModel')?.value || '').trim() || 'gapgpt-qwen-3.5',
    core_api_key: state.settings.coreApiKey,
    default_temperature: state.settings.temperature,
    default_max_tokens: state.settings.maxTokens,
    require_core_auth: document.getElementById('requireCoreAuth')?.checked !== false,
    history_enabled: document.getElementById('historyEnabled')?.checked !== false,
    default_system_prompt: state.settings.systemPrompt,
  };
  try {
    const headers = { 'Content-Type': 'application/json' };
    if (state.settings.coreApiKey) headers['Authorization'] = 'Bearer ' + state.settings.coreApiKey;
    const res = await fetch(API_SETTINGS, { method: 'POST', headers, body: JSON.stringify(payload) });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
    if (data.settings?.core_api_key) {
      state.settings.coreApiKey = data.settings.core_api_key;
      localStorage.setItem('cb_coreApiKey', data.settings.core_api_key);
      document.getElementById('coreApiKey').value = data.settings.core_api_key;
    }
    setSettingsStatus('ذخیره روی سرور انجام شد.');
    alert('تنظیمات روی سرور ذخیره شد');
  } catch (e) {
    setSettingsStatus(String(e.message || e), true);
    alert('خطا در ذخیره سرور: ' + (e.message || e));
  }
}
document.getElementById('btnSaveSettings')?.addEventListener('click', saveSettings);
document.getElementById('btnGenCoreKey')?.addEventListener('click', () => {
  const arr = new Uint8Array(32);
  crypto.getRandomValues(arr);
  document.getElementById('coreApiKey').value = Array.from(arr, (b) => b.toString(16).padStart(2, '0')).join('');
});
loadSettingsForm();

/* ===== Projects ===== */
function renderProjectCards(projects) {
  const list = document.getElementById('projList');
  const st = document.getElementById('projStatus');
  if (!list) return;
  state.projectsCache = projects || [];
  list.innerHTML = '';
  if (st) {
    st.style.color = 'var(--muted)';
    st.textContent = state.projectsCache.length + ' پروژه';
  }
  if (!state.projectsCache.length) {
    list.innerHTML = '<div class="hint">هنوز پروژه‌ای نساخته‌اید. از فرم بالا یکی بسازید.</div>';
    refreshActiveProjectSelect();
    return;
  }
  state.projectsCache.forEach((p) => {
    const card = document.createElement('div');
    card.className = 'hist-item card';
    const status = p.active ? 'فعال' : 'لغو شده';
    const kd = p.knowledge_ready === false ? ' (پوشه دانش ساخته نشد — دسترسی را چک کنید)' : '';
    card.innerHTML =
      '<div class="hist-item-top">' +
      '<span class="hist-id">' + escapeHtml(p.name || '') + '</span>' +
      '<span class="hist-stage">' + escapeHtml(p.slug || '') + '</span>' +
      '<span class="hist-date">' + status + ' · ' + escapeHtml(p.created_at || '') + '</span></div>' +
      '<div class="hist-q"><b>API Key:</b> <code style="direction:ltr;display:inline-block;word-break:break-all">' +
      escapeHtml(p.api_key || '') + '</code></div>' +
      '<div class="hint">دانش: knowledge/projects/' + escapeHtml(p.slug || '') + '/' + kd + '</div>' +
      '<div class="row" style="margin-top:8px">' +
      '<button type="button" class="btn ghost btn-use">استفاده در گفتگو</button>' +
      '<button type="button" class="btn ghost btn-copy">کپی کلید</button>' +
      '<button type="button" class="btn ghost btn-rotate">تعویض کلید</button>' +
      '<button type="button" class="btn danger btn-revoke">لغو</button></div>';
    card.querySelector('.btn-use').onclick = () => {
      state.activeProjectId = p.id;
      localStorage.setItem('cb_activeProjectId', p.id);
      refreshActiveProjectSelect();
      alert('پروژه «' + (p.name || '') + '» برای گفتگو فعال شد.');
    };
    card.querySelector('.btn-copy').onclick = async () => {
      try { await navigator.clipboard.writeText(p.api_key || ''); alert('کپی شد'); }
      catch (_) { prompt('کلید:', p.api_key); }
    };
    card.querySelector('.btn-rotate').onclick = async () => {
      if (!confirm('کلید جدید ساخته شود؟ کلید قبلی باطل می‌شود.')) return;
      const r = await fetch(API_PROJ, { method: 'POST', headers: authHeaders(), body: JSON.stringify({ action: 'rotate', id: p.id }) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) alert(j.error || 'خطا'); else loadProjects();
    };
    card.querySelector('.btn-revoke').onclick = async () => {
      if (!confirm('لغو دسترسی این پروژه؟')) return;
      const r = await fetch(API_PROJ, { method: 'POST', headers: authHeaders(), body: JSON.stringify({ action: 'revoke', id: p.id }) });
      const j = await r.json().catch(() => ({}));
      if (!r.ok) alert(j.error || 'خطا'); else loadProjects();
    };
    list.appendChild(card);
  });
  refreshActiveProjectSelect();
  refreshKbScopeSelect();
}

function refreshActiveProjectSelect() {
  const sel = document.getElementById('activeProject');
  if (!sel) return;
  const current = state.activeProjectId || 'default';
  sel.innerHTML = '';
  const opt0 = document.createElement('option');
  opt0.value = 'default';
  opt0.textContent = 'پیش‌فرض (default)';
  sel.appendChild(opt0);
  (state.projectsCache || []).filter((p) => p.active).forEach((p) => {
    const o = document.createElement('option');
    o.value = p.id;
    o.textContent = (p.name || p.slug || p.id) + ' — ' + (p.slug || '');
    sel.appendChild(o);
  });
  if (![...sel.options].some((o) => o.value === current)) {
    state.activeProjectId = 'default';
    localStorage.setItem('cb_activeProjectId', 'default');
  }
  sel.value = state.activeProjectId || 'default';
}

async function loadProjects() {
  if (!requireKey()) return;
  const list = document.getElementById('projList');
  const st = document.getElementById('projStatus');
  if (list) list.innerHTML = '<div class="hint">بارگذاری…</div>';
  if (st) { st.style.color = 'var(--muted)'; st.textContent = 'در حال دریافت لیست…'; }
  try {
    const res = await fetch(API_PROJ + '?action=list', { headers: authHeaders() });
    let data = {};
    try { data = await res.json(); } catch (_) {
      throw new Error('پاسخ نامعتبر — api/projects.php را چک کنید');
    }
    if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
    renderProjectCards(data.projects || []);
    if (st && data.storage) st.textContent = (data.count || 0) + ' پروژه · ذخیره: ' + data.storage;
  } catch (e) {
    if (list) list.innerHTML = '<div class="hint" style="color:var(--danger)">' + escapeHtml(e.message || String(e)) + '</div>';
    if (st) { st.textContent = e.message || String(e); st.style.color = 'var(--danger)'; }
  }
}

document.getElementById('btnCreateProject')?.addEventListener('click', async () => {
  if (!requireKey()) return;
  const name = (document.getElementById('projName')?.value || '').trim();
  const slug = (document.getElementById('projSlug')?.value || '').trim();
  if (!name) { alert('نام پروژه را وارد کنید'); return; }
  const st = document.getElementById('projStatus');
  if (st) { st.style.color = 'var(--muted)'; st.textContent = 'در حال ساخت…'; }
  try {
    const res = await fetch(API_PROJ, {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify({ action: 'create', name, slug: slug || undefined }),
    });
    let data = {};
    try { data = await res.json(); } catch (_) {
      throw new Error('پاسخ نامعتبر — api/projects.php / دسترسی data را چک کنید');
    }
    if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
    document.getElementById('projName').value = '';
    if (document.getElementById('projSlug')) document.getElementById('projSlug').value = '';
    const key = data.project?.api_key || '';
    // نمایش فوری از پاسخ create (حتی اگر list بعداً خطا بدهد)
    if (Array.isArray(data.projects)) {
      renderProjectCards(data.projects);
    } else if (data.project) {
      const merged = (state.projectsCache || []).filter((x) => x.id !== data.project.id);
      merged.unshift(data.project);
      renderProjectCards(merged);
    }
    if (key) {
      alert('پروژه ساخته شد.\n\nکلید API:\n' + key + '\n\nهمین الان کپی و در اپ ذخیره کنید.');
    } else {
      alert('پروژه ساخته شد.');
    }
    // تلاش مجدد برای sync با سرور
    try { await loadProjects(); } catch (_) {}
  } catch (e) {
    if (st) { st.textContent = e.message || String(e); st.style.color = 'var(--danger)'; }
    alert('خطا: ' + (e.message || e));
  }
});

document.getElementById('btnReloadProjects')?.addEventListener('click', () => loadProjects());
document.getElementById('activeProject')?.addEventListener('change', (e) => {
  state.activeProjectId = e.target.value || 'default';
  localStorage.setItem('cb_activeProjectId', state.activeProjectId);
  const name = e.target.options[e.target.selectedIndex]?.textContent || state.activeProjectId;
  setStatus('پروژه فعال: ' + name);
});

// بارگذاری اولیه لیست پروژه‌ها برای سلکتور (اگر کلید باشد)
if (state.settings.coreApiKey) {
  loadProjects().catch(() => {});
}

/* ===== History ===== */
async function loadHistory() {
  if (!requireKey()) return;
  const q = (document.getElementById('histSearch')?.value || '').trim();
  const perPage = parseInt(document.getElementById('histPerPage')?.value || '20', 10) || 20;
  const list = document.getElementById('histList');
  if (!list) return;
  list.innerHTML = '<div class="hint">در حال بارگذاری…</div>';
  try {
    const params = new URLSearchParams({ action: 'list', page: String(state.histPage), per_page: String(perPage) });
    if (q) params.set('q', q);
    const res = await fetch(API_HIST + '?' + params.toString(), { headers: authHeaders() });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
    state.histTotalPages = data.total_pages || 1;
    const pageInfo = document.getElementById('histPageInfo');
    if (pageInfo) pageInfo.textContent = 'صفحه ' + data.page + ' از ' + (data.total_pages || 1) + ' — جمع ' + (data.total || 0);
    const prev = document.getElementById('histPrev');
    const next = document.getElementById('histNext');
    if (prev) prev.disabled = data.page <= 1;
    if (next) next.disabled = data.page >= (data.total_pages || 1);
    try {
      const st = await fetch(API_HIST + '?action=stats', { headers: authHeaders() });
      const sj = await st.json();
      const hs = document.getElementById('histStats');
      if (st.ok && sj.stats && hs) {
        hs.textContent = 'کل: ' + sj.stats.total + ' | امروز: ' + sj.stats.today + ' | توکن‌ها: ' + sj.stats.total_tokens;
      }
    } catch (_) {}
    list.innerHTML = '';
    if (!(data.items || []).length) {
      list.innerHTML = '<div class="hint">موردی یافت نشد.</div>';
      return;
    }
    (data.items || []).forEach((item) => {
      const card = document.createElement('div');
      card.className = 'hist-item card';
      card.innerHTML =
        '<div class="hist-item-top"><span class="hist-id">#' + item.id + '</span>' +
        '<span class="hist-date">' + escapeHtml(item.created_at || '') + '</span>' +
        '<span class="hist-stage">' + escapeHtml(item.stage_title || item.stage || '') + '</span></div>' +
        '<div class="hist-q"><b>سؤال:</b> ' + escapeHtml((item.user_message || '').slice(0, 160)) + '</div>' +
        '<div class="hist-a"><b>جواب:</b> ' + escapeHtml((item.assistant_reply || '').slice(0, 160)) + '</div>' +
        '<div class="row"><button type="button" class="btn ghost btn-view">جزئیات</button>' +
        '<button type="button" class="btn danger btn-del">حذف</button></div>';
      card.querySelector('.btn-view').onclick = () => showHistDetail(item.id);
      card.querySelector('.btn-del').onclick = async () => {
        if (!confirm('حذف #' + item.id + '؟')) return;
        const r = await fetch(API_HIST, { method: 'POST', headers: authHeaders(), body: JSON.stringify({ action: 'delete', id: item.id }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) alert(j.error || 'خطا'); else loadHistory();
      };
      list.appendChild(card);
    });
  } catch (e) {
    list.innerHTML = '<div class="hint" style="color:var(--danger)">' + escapeHtml(e.message || String(e)) + '</div>';
  }
}
async function showHistDetail(id) {
  const box = document.getElementById('histDetail');
  if (!box) return;
  box.classList.remove('hidden');
  box.innerHTML = 'بارگذاری…';
  const res = await fetch(API_HIST + '?action=get&id=' + id, { headers: authHeaders() });
  const data = await res.json();
  if (!res.ok) { box.innerHTML = data.error || 'خطا'; return; }
  const it = data.item;
  const chunks = Array.isArray(it.used_chunks) ? it.used_chunks.join(', ') : (it.used_chunks || '');
  box.innerHTML =
    '<h3>جزئیات #' + it.id + '</h3>' +
    '<p class="hint">' + escapeHtml(it.created_at || '') + ' · session: ' + escapeHtml(it.session_id || '—') +
    ' · مرحله: ' + escapeHtml(it.stage_title || it.stage || '—') + '</p>' +
    '<p class="hint">توکن: ' + (it.total_tokens || 0) + ' · چانک‌ها: ' + escapeHtml(chunks || '—') + '</p>' +
    '<label>سؤال<textarea rows="4" readonly></textarea></label>' +
    '<label>جواب<textarea rows="10" readonly></textarea></label>' +
    '<button type="button" class="btn ghost" id="btnCloseDetail">بستن</button>';
  const areas = box.querySelectorAll('textarea');
  areas[0].value = it.user_message || '';
  areas[1].value = it.assistant_reply || '';
  document.getElementById('btnCloseDetail').onclick = () => box.classList.add('hidden');
}
document.getElementById('btnHistSearch')?.addEventListener('click', () => { state.histPage = 1; loadHistory(); });
document.getElementById('histPrev')?.addEventListener('click', () => { if (state.histPage > 1) { state.histPage--; loadHistory(); } });
document.getElementById('histNext')?.addEventListener('click', () => { if (state.histPage < state.histTotalPages) { state.histPage++; loadHistory(); } });
document.getElementById('histPerPage')?.addEventListener('change', () => { state.histPage = 1; loadHistory(); });

/* ===== Knowledge ===== */

function kbParams() {
  const p = new URLSearchParams();
  if (state.kbScopeId && state.kbScopeId !== 'default') {
    p.set('project_id', state.kbScopeId);
  }
  return p;
}
function kbBody(obj) {
  const body = Object.assign({}, obj);
  if (state.kbScopeId && state.kbScopeId !== 'default') {
    body.project_id = state.kbScopeId;
  }
  return body;
}
function refreshKbScopeSelect() {
  const sel = document.getElementById('kbScope');
  if (!sel) return;
  const cur = state.kbScopeId || 'default';
  sel.innerHTML = '';
  const o0 = document.createElement('option');
  o0.value = 'default';
  o0.textContent = 'پیش‌فرض (default) — دانش عمومی';
  sel.appendChild(o0);
  (state.projectsCache || []).filter((p) => p.active).forEach((p) => {
    const o = document.createElement('option');
    o.value = p.id;
    o.textContent = (p.name || p.slug) + ' — دانش اختصاصی';
    sel.appendChild(o);
  });
  if (![...sel.options].some((o) => o.value === cur)) {
    state.kbScopeId = 'default';
  }
  sel.value = state.kbScopeId || 'default';
  const hint = document.getElementById('kbScopeHint');
  if (hint) {
    hint.textContent = state.kbScopeId === 'default'
      ? 'در حال ویرایش دانش پیش‌فرض. همه پروژه‌های بدون دانش اختصاصی از این استفاده می‌کنند.'
      : 'در حال ویرایش دانش اختصاصی این پروژه. تا وقتی چیزی ننویسید، چت از پیش‌فرض می‌خواند.';
  }
}


function setKbStatus(msg, err) {
  const el = document.getElementById('kbStatus');
  if (!el) return;
  el.textContent = msg;
  el.style.color = err ? 'var(--danger)' : 'var(--muted)';
}
document.querySelectorAll('.tab').forEach((tab) => {
  tab.addEventListener('click', () => {
    document.querySelectorAll('.tab').forEach((t) => t.classList.remove('active'));
    tab.classList.add('active');
    const name = tab.dataset.tab;
    ['fields', 'chunks', 'stages', 'script', 'guide'].forEach((p) => {
      document.getElementById('pane-' + p)?.classList.toggle('hidden', p !== name);
    });
    document.getElementById('chunkList')?.classList.toggle('hidden', name !== 'chunks');
    document.getElementById('stageList')?.classList.toggle('hidden', name !== 'stages');
    document.getElementById('btnNewChunk')?.classList.toggle('hidden', name !== 'chunks');
    document.getElementById('fieldsScriptList')?.classList.toggle('hidden', name !== 'fields');
    document.getElementById('fieldsKnowledgeList')?.classList.toggle('hidden', name !== 'fields');
    if (name === 'fields') loadFieldsDoc();
    if (name === 'chunks') loadChunkList();
    if (name === 'stages') loadStagesEditor();
    if (name === 'script') loadScript();
  });
});
async function loadChunkList() {
  if (!requireKey()) return;
  const list = document.getElementById('chunkList');
  if (!list) return;
  list.innerHTML = '<div style="padding:8px;color:var(--muted)">بارگذاری…</div>';
  try {
    const qs = kbParams(); qs.set('action','list');
    const res = await fetch(API_KB + '?' + qs.toString(), { headers: authHeaders() });
    const data = await res.json();
    if (!res.ok) { setKbStatus(data.error || 'خطا', true); list.innerHTML = ''; return; }
    list.innerHTML = '';
    if (!(data.chunks || []).length) {
      list.innerHTML = '<div class="hint">این منبع خالی است. چانک جدید بسازید یا از پیش‌فرض کپی کنید.</div>';
    }
    (data.chunks || []).forEach((c) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = (c.title || c.id) + ' · ' + (c.type || '');
      btn.className = state.currentChunkId === c.id ? 'active' : '';
      btn.onclick = () => loadChunk(c.id);
      list.appendChild(btn);
    });
    const scopeLabel = data.scope === 'project'
      ? ('پروژه: ' + ((data.project && (data.project.name || data.project.slug)) || state.kbScopeId))
      : 'پیش‌فرض';
    setKbStatus((data.count || 0) + ' چانک · ' + scopeLabel);
    const hint = document.getElementById('kbScopeHint');
    if (hint && data.knowledge_write) {
      hint.textContent = 'ذخیره در: ' + data.knowledge_write + (data.scope === 'project' ? ' (اختصاصی پروژه)' : ' (پیش‌فرض)');
    }
  } catch (e) {
    list.innerHTML = '';
    setKbStatus(String(e.message || e), true);
  }
}
async function loadChunk(id) {
  const qs = kbParams(); qs.set('action','get'); qs.set('id', id);
  const res = await fetch(API_KB + '?' + qs.toString(), { headers: authHeaders() });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  const c = data.chunk;
  state.currentChunkId = c.id;
  document.getElementById('edId').value = c.id;
  document.getElementById('edTitle').value = c.title || '';
  document.getElementById('edKeywords').value = (c.keywords || []).join(', ');
  document.getElementById('edType').value = c.type || 'general';
  document.getElementById('edPriority').value = c.priority || 'normal';
  document.getElementById('edWhen').value = c.when || '';
  document.getElementById('edDont').value = c.dont || '';
  document.getElementById('edContent').value = c.content || '';
  setKbStatus('بارگذاری: ' + c.id);
}
async function saveChunk() {
  if (!requireKey()) return;
  const id = document.getElementById('edId').value.trim();
  if (!id) { setKbStatus('چانک انتخاب نشده', true); return; }
  const body = {
    action: 'save_chunk', id,
    title: document.getElementById('edTitle').value.trim(),
    keywords: document.getElementById('edKeywords').value,
    type: document.getElementById('edType').value,
    priority: document.getElementById('edPriority').value,
    when: document.getElementById('edWhen').value,
    dont: document.getElementById('edDont').value,
    content: document.getElementById('edContent').value,
  };
  const res = await fetch(API_KB, { method: 'POST', headers: authHeaders(), body: JSON.stringify(kbBody(body)) });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  setKbStatus('چانک ذخیره شد' + (data.scope === 'project' ? ' (پروژه)' : ' (پیش‌فرض)'));
  loadChunkList();
}
async function createChunk() {
  if (!requireKey()) return;
  const title = prompt('عنوان چانک:', 'چانک جدید');
  if (!title) return;
  const res = await fetch(API_KB, { method: 'POST', headers: authHeaders(), body: JSON.stringify(kbBody({ action: 'create_chunk', title })) });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  await loadChunkList();
  await loadChunk(data.id);
}
async function deleteChunk() {
  const id = document.getElementById('edId').value.trim();
  if (!id || !confirm('حذف ' + id + '؟')) return;
  const res = await fetch(API_KB, { method: 'POST', headers: authHeaders(), body: JSON.stringify(kbBody({ action: 'delete_chunk', id })) });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  state.currentChunkId = null;
  setKbStatus('حذف شد');
  loadChunkList();
}
async function loadScript() {
  if (!requireKey()) return;
  const qs = kbParams(); qs.set('action','script');
  const res = await fetch(API_KB + '?' + qs.toString(), { headers: authHeaders() });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  document.getElementById('edScript').value = data.content || '';
  setKbStatus('اسکریپت · ' + (data.scope === 'project' ? 'پروژه' : 'پیش‌فرض') + (data.empty ? ' (خالی)' : ''));
}
async function saveScript() {
  if (!requireKey()) return;
  const res = await fetch(API_KB, { method: 'POST', headers: authHeaders(), body: JSON.stringify(kbBody({ action: 'save_script', content: document.getElementById('edScript').value })) });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  setKbStatus('اسکریپت ذخیره شد');
}
async function loadStagesEditor() {
  if (!requireKey()) return;
  const qs = kbParams(); qs.set('action','stages');
  const res = await fetch(API_KB + '?' + qs.toString(), { headers: authHeaders() });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  document.getElementById('edStages').value = JSON.stringify(data.stages || [], null, 2);
  const side = document.getElementById('stageList');
  if (side) {
    side.innerHTML = '';
    (data.stages || []).forEach((s) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = (s.order || '') + '. ' + (s.title || s.id);
      side.appendChild(b);
    });
  }
  setKbStatus((data.stages || []).length + ' مرحله · ' + (data.scope === 'project' ? 'پروژه' : 'پیش‌فرض'));
}
async function saveStages() {
  if (!requireKey()) return;
  let stages;
  try { stages = JSON.parse(document.getElementById('edStages').value); }
  catch (e) { setKbStatus('JSON نامعتبر: ' + e.message, true); return; }
  const res = await fetch(API_KB, { method: 'POST', headers: authHeaders(), body: JSON.stringify(kbBody({ action: 'save_stages', stages })) });
  const data = await res.json();
  if (!res.ok) { setKbStatus(data.error || 'خطا', true); return; }
  setKbStatus('مراحل ذخیره شد (' + data.count + ')');
  loadStagesEditor();
}
document.getElementById('btnSaveChunk')?.addEventListener('click', saveChunk);
document.getElementById('btnNewChunk')?.addEventListener('click', createChunk);
document.getElementById('btnDeleteChunk')?.addEventListener('click', deleteChunk);
document.getElementById('btnSaveScript')?.addEventListener('click', saveScript);
document.getElementById('btnSaveStages')?.addEventListener('click', saveStages);

// مهم: تغییر منبع دانش (پیش‌فرض / پروژه)
document.getElementById('kbScope')?.addEventListener('change', async (e) => {
  state.kbScopeId = e.target.value || 'default';
  localStorage.setItem('cb_kbScopeId', state.kbScopeId);
  try { await loadFieldsDoc(); } catch (_) {}
  state.currentChunkId = null;
  // پاک کردن فرم
  const edId = document.getElementById('edId');
  if (edId) edId.value = '';
  const edContent = document.getElementById('edContent');
  if (edContent) edContent.value = '';
  const edScript = document.getElementById('edScript');
  if (edScript) edScript.value = '';
  const edStages = document.getElementById('edStages');
  if (edStages) edStages.value = '';
  refreshKbScopeSelect();
  setKbStatus('در حال بارگذاری دانش…');
  await loadChunkList();
  const activeTab = document.querySelector('.tab.active')?.dataset?.tab;
  if (activeTab === 'script') await loadScript();
  if (activeTab === 'stages') await loadStagesEditor();
});

$input?.focus();


/* ——— فیلدهای ساختاری دانش ——— */


let fieldsDoc = null;
let selectedFieldRef = null;
let fieldsGroupFilter = 'all';

const FIELD_GROUP_LABELS = {
  all: 'همه',
  identity: 'هویت',
  product: 'محصول',
  product_template: 'قالب محصول',
  contact: 'تماس',
  competition: 'رقبا',
  pricing: 'قیمت',
  trust: 'اعتماد',
  sales_process: 'فروش',
  process: 'فرآیند',
  audience: 'مخاطب',
  objections: 'اعتراض',
  templates: 'قالب خالی',
  knowledge: 'عمومی',
  script: 'اسکریپت',
  stages: 'مراحل',
};

function fieldsStatus(msg, isErr) {
  const st = document.getElementById('fieldsStatus');
  if (!st) return;
  st.textContent = msg || '';
  st.style.color = isErr ? 'var(--danger)' : 'var(--muted)';
  if (isErr) st.style.background = 'rgba(239,68,68,0.15)';
  else st.style.background = 'rgba(59,130,246,0.12)';
}
function fieldsDebugShow(obj) {
  const el = document.getElementById('fieldsDebug');
  if (!el) return;
  el.style.display = 'block';
  try { el.textContent = typeof obj === 'string' ? obj : JSON.stringify(obj, null, 2); }
  catch (e) { el.textContent = String(obj); }
}

function fieldsIsEmpty(doc) {
  if (!doc || typeof doc !== 'object') return true;
  const k = (doc.knowledge_fields || []).length;
  const s = (doc.script_sections || []).length;
  return k === 0 && s === 0;
}

async function loadFieldsDoc(opts) {
  opts = opts || {};
  if (!requireKey()) {
    fieldsStatus('کلید هسته را در تنظیمات وارد کنید', true);
    return;
  }
  fieldsStatus('در حال بارگذاری فیلدها…');
  try {
    const qs = kbParams();
    qs.set('action', 'fields');
    const url = API_FIELDS + '?' + qs.toString();
    fieldsDebugShow({ step: 'GET fields', url: url, apiBase: window.CHATBOT_API_BASE || '' });
    const res = await fetch(url, { headers: authHeaders() });
    let data = {};
    try { data = await res.json(); } catch (_) { data = { parse_error: true, status: res.status }; }
    if (!res.ok) {
      fieldsStatus(data.error || ('خطای HTTP ' + res.status + ' — URL: ' + url), true);
      fieldsDebugShow(data);
      return;
    }
    fieldsDoc = data.fields || null;
    if (!fieldsDoc || fieldsIsEmpty(fieldsDoc)) {
      // خودکار مهاجرت از script/chunks
      fieldsStatus('فیلد خالی بود — در حال بازسازی از دانش فعلی…');
      const mres = await fetch(API_FIELDS, {
        method: 'POST',
        headers: authHeaders(),
        body: JSON.stringify(kbBody({ action: 'migrate_fields' })),
      });
      let mdata = {};
      try { mdata = await mres.json(); } catch (_) { mdata = {}; }
      if (mres.ok && mdata.fields) {
        fieldsDoc = mdata.fields;
        data = mdata;
      }
    }
    if (!fieldsDoc) fieldsDoc = { variables: {}, script_sections: [], knowledge_fields: [], stages: [], meta: {} };
    fieldsDebugShow({
      apiBase: window.CHATBOT_API_BASE,
      scope: data.scope,
      knowledge_write: data.knowledge_write,
      knowledge_fields: (fieldsDoc.knowledge_fields || []).length,
      script_sections: (fieldsDoc.script_sections || []).length,
      sample: ((fieldsDoc.knowledge_fields || [])[0] || {}).title || null
    });
    selectedFieldRef = null;
    fieldsGroupFilter = 'all';
    renderFieldsVariables();
    renderFieldsGroupFilters();
    renderFieldsScriptList();
    renderFieldsKnowledgeList();
    clearFieldEditor();
    const scope = data.scope === 'project'
      ? ('پروژه ' + ((data.project && (data.project.name || data.project.slug)) || state.kbScopeId))
      : 'پیش‌فرض';
    fieldsStatus(
      'OK — ' + scope +
      ' | دانش: ' + ((fieldsDoc.knowledge_fields || []).length) +
      ' | اسکریپت: ' + ((fieldsDoc.script_sections || []).length) +
      ' | متغیر: ' + Object.keys(fieldsDoc.variables || {}).length +
      (data.knowledge_write ? (' | مسیر: ' + data.knowledge_write) : '')
    );
  } catch (e) {
    fieldsStatus('خطا در بارگذاری فیلدها: ' + (e.message || e), true);
  }
}

function renderFieldsVariables() {
  const box = document.getElementById('fieldsVariables');
  if (!box || !fieldsDoc) return;
  const vars = fieldsDoc.variables || {};
  const labels = {
    brand_name: 'نام برند / مجموعه',
    primary_product: 'محصول اصلی',
    preferred_spec: 'مشخصه پیشنهادی (مثلاً 999.9)',
    default_city: 'شهر پیش‌فرض',
    competitor_example: 'نمونه رقیب',
    recommended_brand: 'برند پیشنهادی خودمان',
    industry: 'صنعت',
    business_type: 'نوع کسب‌وکار',
    tone: 'لحن گفتگو',
    website: 'وب‌سایت',
    telegram: 'تلگرام',
    instagram: 'اینستاگرام',
    working_hours: 'ساعت کاری',
    currency_label: 'واحد پول',
    min_horizon: 'افق پیشنهادی نگهداری',
    cta_default: 'فراخوان اقدام پیش‌فرض',
  };
  box.innerHTML = '';
  const keys = Array.from(new Set([...Object.keys(labels), ...Object.keys(vars)]));
  keys.forEach((k) => {
    const wrap = document.createElement('label');
    const title = document.createElement('span');
    title.textContent = labels[k] || k;
    title.style.display = 'block';
    title.style.marginBottom = '4px';
    const inp = document.createElement('input');
    inp.type = 'text';
    inp.dataset.varKey = k;
    inp.value = vars[k] || '';
    inp.placeholder = labels[k] || k;
    inp.addEventListener('change', () => {
      if (!fieldsDoc.variables) fieldsDoc.variables = {};
      fieldsDoc.variables[k] = inp.value;
    });
    wrap.appendChild(title);
    wrap.appendChild(inp);
    box.appendChild(wrap);
  });
}

function renderFieldsGroupFilters() {
  const box = document.getElementById('fieldsGroupFilters');
  if (!box || !fieldsDoc) return;
  const counts = { all: (fieldsDoc.knowledge_fields || []).length };
  (fieldsDoc.knowledge_fields || []).forEach((f) => {
    const g = f.ui_group || 'knowledge';
    counts[g] = (counts[g] || 0) + 1;
  });
  const order = ['all','identity','product','contact','competition','pricing','trust','sales_process','process','audience','objections','templates','product_template','knowledge'];
  const groups = order.filter((g) => g === 'all' || counts[g]);
  Object.keys(counts).forEach((g) => { if (!groups.includes(g)) groups.push(g); });
  box.innerHTML = '';
  groups.forEach((g) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'group-chip' + (fieldsGroupFilter === g ? ' active' : '');
    b.textContent = (FIELD_GROUP_LABELS[g] || g) + ' (' + (counts[g] || 0) + ')';
    b.addEventListener('click', (ev) => {
      ev.preventDefault();
      fieldsGroupFilter = g;
      renderFieldsGroupFilters();
      renderFieldsKnowledgeList();
    });
    box.appendChild(b);
  });
}

function renderFieldsScriptList() {
  const box = document.getElementById('fieldsScriptList');
  if (!box || !fieldsDoc) return;
  const list = fieldsDoc.script_sections || [];
  box.innerHTML = '';
  if (!list.length) {
    box.innerHTML = '<div class="hint">بخش اسکریپتی نیست. «بازسازی» یا «بخش جدید» را بزنید.</div>';
    return;
  }
  list.forEach((s, idx) => {
    const el = document.createElement('button');
    el.type = 'button';
    el.className = 'item' + (selectedFieldRef && selectedFieldRef.kind === 'script' && selectedFieldRef.index === idx ? ' active' : '');
    el.style.textAlign = 'right';
    el.style.width = '100%';
    el.innerHTML = '<strong>' + escapeHtml(s.title || s.id || ('بخش ' + (idx + 1))) + '</strong>' +
      (s.when_label ? '<small style="display:block;opacity:.75">' + escapeHtml(s.when_label) + '</small>' : '');
    el.addEventListener('click', () => selectScriptField(idx));
    box.appendChild(el);
  });
}

function renderFieldsKnowledgeList() {
  const box = document.getElementById('fieldsKnowledgeList');
  if (!box || !fieldsDoc) return;
  const list = fieldsDoc.knowledge_fields || [];
  box.innerHTML = '';
  let shown = 0;
  list.forEach((f, idx) => {
    const g = f.ui_group || 'knowledge';
    if (fieldsGroupFilter !== 'all' && g !== fieldsGroupFilter) return;
    shown++;
    const el = document.createElement('button');
    el.type = 'button';
    el.className = 'item' + (selectedFieldRef && selectedFieldRef.kind === 'knowledge' && selectedFieldRef.index === idx ? ' active' : '');
    el.style.textAlign = 'right';
    el.style.width = '100%';
    const empty = !(f.content || '').trim();
    const title = (f.when_label || f.title || f.id || 'بدون عنوان') + (empty ? ' (خالی)' : '');
    el.innerHTML = '<strong>' + escapeHtml(title) + '</strong>' +
      '<small style="display:block;opacity:.75">' +
      escapeHtml([FIELD_GROUP_LABELS[g] || g, f.title || '', (f.trigger_keywords || []).slice(0, 4).join('، ')].filter(Boolean).join(' | ')) +
      '</small>';
    el.addEventListener('click', () => selectKnowledgeField(idx));
    box.appendChild(el);
  });
  if (!shown) {
    box.innerHTML = '<div class="hint">در این گروه موردی نیست. فیلتر «همه» را بزنید یا فیلد جدید بسازید.</div>';
  }
}

function clearFieldEditor() {
  selectedFieldRef = null;
  const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
  set('fieldId', '');
  set('fieldIdVisible', '');
  set('fieldTitle', '');
  set('fieldWhen', '');
  set('fieldKeywords', '');
  set('fieldDont', '');
  set('fieldContent', '');
  set('fieldKind', 'knowledge');
  const params = document.getElementById('fieldParamsList');
  if (params) params.innerHTML = '';
}

function selectScriptField(idx) {
  if (!fieldsDoc) return;
  selectedFieldRef = { kind: 'script', index: idx };
  const s = fieldsDoc.script_sections[idx];
  document.getElementById('fieldKind').value = 'script';
  document.getElementById('fieldId').value = s.id || '';
  document.getElementById('fieldIdVisible').value = s.id || '';
  document.getElementById('fieldTitle').value = s.title || '';
  document.getElementById('fieldWhen').value = s.when_label || '';
  document.getElementById('fieldKeywords').value = '';
  document.getElementById('fieldDont').value = '';
  document.getElementById('fieldContent').value = s.content || '';
  if (document.getElementById('fieldGroup')) document.getElementById('fieldGroup').value = s.ui_group || 'script';
  if (document.getElementById('fieldType')) document.getElementById('fieldType').value = 'general';
  if (document.getElementById('fieldPriority')) document.getElementById('fieldPriority').value = 'normal';
  renderParamsEditor([]);
  renderFieldsScriptList();
  renderFieldsKnowledgeList();
  const h = document.getElementById('fieldEditorHeading');
  if (h) h.textContent = 'ویرایش بخش اسکریپت: ' + (s.title || s.id);
}

function selectKnowledgeField(idx) {
  if (!fieldsDoc) return;
  selectedFieldRef = { kind: 'knowledge', index: idx };
  const f = fieldsDoc.knowledge_fields[idx];
  document.getElementById('fieldKind').value = 'knowledge';
  document.getElementById('fieldId').value = f.id || '';
  document.getElementById('fieldIdVisible').value = f.id || '';
  document.getElementById('fieldTitle').value = f.title || '';
  document.getElementById('fieldWhen').value = f.when_label || f.when || '';
  document.getElementById('fieldKeywords').value = (f.trigger_keywords || []).join('، ');
  document.getElementById('fieldDont').value = f.dont || '';
  document.getElementById('fieldContent').value = f.content || '';
  if (document.getElementById('fieldGroup')) document.getElementById('fieldGroup').value = f.ui_group || 'knowledge';
  if (document.getElementById('fieldType')) document.getElementById('fieldType').value = f.type || 'general';
  if (document.getElementById('fieldPriority')) document.getElementById('fieldPriority').value = f.priority || 'normal';
  renderParamsEditor(f.editable_params || []);
  renderFieldsScriptList();
  renderFieldsKnowledgeList();
  const h = document.getElementById('fieldEditorHeading');
  if (h) h.textContent = 'ویرایش دانش: ' + (f.when_label || f.title || f.id);
}

function renderParamsEditor(params) {
  const box = document.getElementById('fieldParamsList');
  if (!box) return;
  box.innerHTML = '';
  (params || []).forEach((p, i) => {
    const row = document.createElement('div');
    row.className = 'param-row';
    const k = document.createElement('input');
    k.placeholder = 'کلید (مثلاً competitor_name)';
    k.value = p.key || '';
    k.dataset.paramIdx = String(i);
    k.dataset.paramField = 'key';
    const l = document.createElement('input');
    l.placeholder = 'برچسب فارسی';
    l.value = p.label || '';
    l.dataset.paramIdx = String(i);
    l.dataset.paramField = 'label';
    const v = document.createElement('input');
    v.placeholder = 'مقدار (مثلاً نام رقیب)';
    v.value = p.value || '';
    v.dataset.paramIdx = String(i);
    v.dataset.paramField = 'value';
    row.appendChild(k);
    row.appendChild(l);
    row.appendChild(v);
    box.appendChild(row);
  });
}

function collectParamsFromEditor() {
  const box = document.getElementById('fieldParamsList');
  if (!box) return [];
  const map = {};
  box.querySelectorAll('input').forEach((inp) => {
    const i = inp.dataset.paramIdx;
    const f = inp.dataset.paramField;
    if (i == null || !f) return;
    if (!map[i]) map[i] = { key: '', label: '', value: '' };
    map[i][f] = inp.value;
  });
  return Object.keys(map)
    .sort((a, b) => Number(a) - Number(b))
    .map((k) => map[k])
    .filter((p) => (p.key || p.label || p.value).trim() !== '');
}

function applyCurrentFieldToDoc() {
  if (!selectedFieldRef || !fieldsDoc) {
    fieldsStatus('ابتدا یک فیلد را از لیست انتخاب کنید', true);
    return false;
  }
  const idx = selectedFieldRef.index;
  const title = document.getElementById('fieldTitle').value;
  const when = document.getElementById('fieldWhen').value;
  const content = document.getElementById('fieldContent').value;
  const kwRaw = document.getElementById('fieldKeywords').value || '';
  const kw = kwRaw.split(/[,،]/).map((x) => x.trim()).filter(Boolean);
  const idVisible = (document.getElementById('fieldIdVisible').value || '').trim();
  const group = document.getElementById('fieldGroup') ? document.getElementById('fieldGroup').value : 'knowledge';
  const dont = document.getElementById('fieldDont') ? document.getElementById('fieldDont').value : '';
  const type = document.getElementById('fieldType') ? document.getElementById('fieldType').value : 'general';
  const priority = document.getElementById('fieldPriority') ? document.getElementById('fieldPriority').value : 'normal';

  if (selectedFieldRef.kind === 'script') {
    fieldsDoc.script_sections[idx].title = title;
    fieldsDoc.script_sections[idx].content = content;
    fieldsDoc.script_sections[idx].when_label = when;
    fieldsDoc.script_sections[idx].ui_group = group || 'script';
    if (idVisible) fieldsDoc.script_sections[idx].id = idVisible;
  } else {
    fieldsDoc.knowledge_fields[idx].title = title;
    fieldsDoc.knowledge_fields[idx].content = content;
    fieldsDoc.knowledge_fields[idx].when_label = when;
    fieldsDoc.knowledge_fields[idx].when = when;
    fieldsDoc.knowledge_fields[idx].trigger_keywords = kw;
    fieldsDoc.knowledge_fields[idx].dont = dont;
    fieldsDoc.knowledge_fields[idx].type = type;
    fieldsDoc.knowledge_fields[idx].priority = priority;
    fieldsDoc.knowledge_fields[idx].ui_group = group || 'knowledge';
    fieldsDoc.knowledge_fields[idx].editable_params = collectParamsFromEditor();
    if (idVisible) fieldsDoc.knowledge_fields[idx].id = idVisible.replace(/[^a-zA-Z0-9_\-]/g, '');
  }
  renderFieldsScriptList();
  renderFieldsKnowledgeList();
  fieldsStatus('اعمال شد روی حافظه موقت — «ذخیره همه + کامپایل» را بزنید');
  return true;
}

async function saveAllFields() {
  if (!requireKey()) return;
  if (!fieldsDoc) {
    fieldsStatus('چیزی برای ذخیره نیست', true);
    return;
  }
  if (selectedFieldRef) applyCurrentFieldToDoc();
  document.querySelectorAll('#fieldsVariables input[data-var-key]').forEach((inp) => {
    if (!fieldsDoc.variables) fieldsDoc.variables = {};
    fieldsDoc.variables[inp.dataset.varKey] = inp.value;
  });
  fieldsStatus('در حال ذخیره…');
  try {
    const res = await fetch(API_FIELDS, {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify(kbBody({ action: 'save_fields', fields: fieldsDoc })),
    });
    const data = await res.json();
    if (!res.ok) {
      fieldsStatus(data.error || 'خطای ذخیره', true);
      return;
    }
    fieldsDoc = data.fields || fieldsDoc;
    fieldsStatus('ذخیره و کامپایل شد ✓');
    renderFieldsVariables();
    renderFieldsGroupFilters();
    renderFieldsScriptList();
    renderFieldsKnowledgeList();
  } catch (e) {
    fieldsStatus('خطا در ذخیره: ' + (e.message || e), true);
  }
}

async function migrateFieldsFromRuntime() {
  if (!requireKey()) return;
  if (!confirm('فیلدها از روی script و chunks فعلی این منبع بازسازی شوند؟')) return;
  fieldsStatus('در حال بازسازی…');
  try {
    const res = await fetch(API_FIELDS, {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify(kbBody({ action: 'migrate_fields' })),
    });
    const data = await res.json();
    if (!res.ok) {
      fieldsStatus(data.error || 'مهاجرت ناموفق', true);
      return;
    }
    fieldsDoc = data.fields || fieldsDoc;
    fieldsGroupFilter = 'all';
    renderFieldsVariables();
    renderFieldsGroupFilters();
    renderFieldsScriptList();
    renderFieldsKnowledgeList();
    fieldsStatus(
      'بازسازی شد — دانش: ' + ((fieldsDoc.knowledge_fields || []).length) +
      ' | اسکریپت: ' + ((fieldsDoc.script_sections || []).length)
    );
  } catch (e) {
    fieldsStatus('خطای مهاجرت: ' + (e.message || e), true);
  }
}

function addKnowledgeField() {
  if (!fieldsDoc) fieldsDoc = { variables: {}, script_sections: [], knowledge_fields: [], stages: [], meta: {} };
  if (!fieldsDoc.knowledge_fields) fieldsDoc.knowledge_fields = [];
  const id = 'field-' + Date.now();
  fieldsDoc.knowledge_fields.push({
    id,
    title: 'فیلد جدید',
    when_label: 'وقتی ...',
    trigger_keywords: [],
    type: 'general',
    priority: 'normal',
    when: '',
    dont: '',
    content: '',
    ui_group: 'templates',
    editable_params: [],
  });
  fieldsGroupFilter = 'all';
  renderFieldsGroupFilters();
  renderFieldsKnowledgeList();
  selectKnowledgeField(fieldsDoc.knowledge_fields.length - 1);
}

function addScriptSection() {
  if (!fieldsDoc) fieldsDoc = { variables: {}, script_sections: [], knowledge_fields: [], stages: [], meta: {} };
  if (!fieldsDoc.script_sections) fieldsDoc.script_sections = [];
  const n = fieldsDoc.script_sections.length + 1;
  fieldsDoc.script_sections.push({
    id: 'script_' + n,
    title: 'بخش جدید',
    when_label: 'همیشه / موقعیت دلخواه',
    content: '',
    order: n,
    ui_group: 'script',
  });
  renderFieldsScriptList();
  selectScriptField(fieldsDoc.script_sections.length - 1);
}

function deleteSelectedField() {
  if (!selectedFieldRef || !fieldsDoc) return;
  if (!confirm('این فیلد حذف شود؟ برای نهایی شدن بعداً ذخیره کنید.')) return;
  const { kind, index } = selectedFieldRef;
  if (kind === 'script') fieldsDoc.script_sections.splice(index, 1);
  else fieldsDoc.knowledge_fields.splice(index, 1);
  clearFieldEditor();
  renderFieldsScriptList();
  renderFieldsKnowledgeList();
  renderFieldsGroupFilters();
  fieldsStatus('حذف شد از حافظه موقت — ذخیره را بزنید');
}

document.getElementById('btnSaveField')?.addEventListener('click', () => applyCurrentFieldToDoc());
document.getElementById('btnSaveAllFields')?.addEventListener('click', () => saveAllFields());
document.getElementById('btnSaveAllFields2')?.addEventListener('click', () => saveAllFields());
document.getElementById('btnMigrateFields')?.addEventListener('click', () => migrateFieldsFromRuntime());
document.getElementById('btnAddKnowledgeField')?.addEventListener('click', () => addKnowledgeField());
document.getElementById('btnAddScriptSection')?.addEventListener('click', () => addScriptSection());
document.getElementById('btnDeleteField')?.addEventListener('click', () => deleteSelectedField());
document.getElementById('btnAddParam')?.addEventListener('click', () => {
  const cur = collectParamsFromEditor();
  cur.push({ key: '', label: '', value: '' });
  renderParamsEditor(cur);
});

