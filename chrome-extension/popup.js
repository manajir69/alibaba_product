// Alibaba → WooCommerce Importer — Popup Script

let scrapedData = null;
let selectedImages = [];

// ── Scraper (runs INSIDE the Alibaba page via executeScript) ─────────
// Must be fully self-contained — no outside references.
function scrapeInPage() {
  function meta(name) {
    const el = document.querySelector(`meta[property="${name}"], meta[name="${name}"]`);
    return el ? (el.content || '').trim() : '';
  }

  const data = { title: '', description: '', specs: {}, price: '', images: [], url: location.href.split('?')[0] };

  const h1 = document.querySelector('h1');
  if (h1) data.title = h1.innerText.trim().replace(/\s*[-|–]\s*Alibaba\.com.*$/i, '').trim();
  if (!data.title) data.title = (document.title || '').replace(/\s*-\s*Buy\s+.*?on\s+Alibaba\.com.*$/i, '').trim();

  const intro = meta('og:description') || meta('description') || '';

  // ── Images ──
  // A URL is a real PRODUCT photo only if it lives under /kf/ (Alibaba's product
  // image folder). Icons, badges and decorations live under /imgextra/ or are tiny
  // "tps-60-60" sprites — we exclude those. We also drop obvious thumbnail sizes.
  const isProductImg = (u) =>
    u && u.includes('/kf/') && !/imgextra|tps-\d+-\d+|_(?:50|60|72|80|100|120)x/i.test(u);

  const ordered = [];   // keep gallery order
  const seen = new Set();
  const addImg = (u) => {
    if (!u) return;
    u = u.split('?')[0];
    if (!isProductImg(u)) return;
    // Normalise to a stable key (ignore size suffix) so we don't add dupes
    const key = u.replace(/_\d+x\d+q?\d*\.jpg$/i, '').replace(/\.jpg_\d+x\d+q?\d*\.jpg$/i, '.jpg');
    if (seen.has(key)) return;
    seen.add(key);
    ordered.push(u);
  };

  // 1. PRIMARY source — the product gallery module (correct, ordered)
  const galleryEl = document.querySelector('.module_productImage, [class*="productImage"]');
  if (galleryEl) {
    galleryEl.querySelectorAll('img').forEach(img => addImg(img.src || img.getAttribute('data-src') || ''));
  }

  // 2. FALLBACK — detailData JSON (base kf urls)
  if (ordered.length === 0) {
    try {
      if (window.detailData) {
        const raw = JSON.stringify(window.detailData);
        (raw.match(/https?:\/\/[a-z0-9.@\/]*alicdn\.com\/[^"\\]*\/kf\/[A-Za-z0-9_]+\.jpg/gi) || [])
          .forEach(addImg);
      }
    } catch (e) {}
  }

  data.images = ordered.slice(0, 10);

  // Price from detailData
  try {
    if (window.detailData) {
      const pm = JSON.stringify(window.detailData).match(/"price"\s*:\s*"?([\d.]+)"?/);
      if (pm) data.price = pm[1];
    }
  } catch (e) {}

  if (data.images.length === 0) {
    const og = meta('og:image');
    if (og && og.includes('/kf/')) data.images.push(og.split('?')[0]);
  }
  if (!data.price) {
    const el = document.querySelector('.price-range, .product-price-value, [class*="price-value"], [class*="price--"]');
    if (el) { const m = el.innerText.replace(/,/g, '').match(/[\d.]+/); if (m) data.price = m[0]; }
  }

  // ── Specifications from Key attributes table ──
  const attrEl = document.querySelector('.module_attribute, [class*="module_attribute"]');
  if (attrEl) {
    const items = attrEl.innerText.split('\n').map(t => t.trim())
      .filter(t => t && !/^key attributes$/i.test(t));
    for (let i = 0; i + 1 < items.length; i += 2) {
      if (items[i].length < 60 && items[i + 1].length < 120) data.specs[items[i]] = items[i + 1];
    }
  }

  // ── Build rich HTML description: intro + specs table ──
  let html = intro ? '<p>' + intro + '</p>' : '';
  const specKeys = Object.keys(data.specs);
  if (specKeys.length) {
    html += '<h3>Specifications</h3><table style="width:100%;border-collapse:collapse;">';
    specKeys.forEach(k => {
      html += '<tr>'
        + '<td style="padding:8px;border:1px solid #eee;font-weight:600;width:45%;">' + k + '</td>'
        + '<td style="padding:8px;border:1px solid #eee;">' + data.specs[k] + '</td></tr>';
    });
    html += '</table>';
  }
  data.description = html || intro;

  return data;
}

// ── Helpers ─────────────────────────────────────────────────────────
function showState(id) {
  document.querySelectorAll('.state').forEach(el => el.classList.remove('active'));
  const el = document.getElementById('state-' + id);
  if (el) el.classList.add('active');
}

function showError(msg) {
  const box = document.getElementById('error-box');
  box.style.display = 'block';
  box.innerHTML = `<div class="error-card">❌ ${msg}</div>`;
}

function hideError() {
  document.getElementById('error-box').style.display = 'none';
}

// ── Load Settings ────────────────────────────────────────────────────
async function getSettings() {
  return new Promise(resolve => {
    chrome.storage.local.get(['wp_url', 'api_key'], resolve);
  });
}

// ── Render Images ────────────────────────────────────────────────────
function renderImages(images) {
  const container = document.getElementById('images-container');
  if (!images || images.length === 0) {
    container.innerHTML = '<div class="no-images">📷 কোনো image পাওয়া যায়নি</div>';
    selectedImages = [];
    return;
  }

  selectedImages = images.slice(0, 8);

  const row = document.createElement('div');
  row.className = 'images-row';

  selectedImages.forEach((src, i) => {
    const img = document.createElement('img');
    img.className = 'thumb selected';
    img.src = src;
    img.title = src;
    img.onerror = () => {
      img.style.display = 'none';
      selectedImages[i] = null;
    };
    img.onclick = () => {
      img.classList.toggle('selected');
    };
    row.appendChild(img);
  });

  const countEl = document.createElement('div');
  countEl.className = 'img-count';
  countEl.textContent = `${images.length} image পাওয়া গেছে — click করে deselect করুন`;

  container.innerHTML = '';
  container.appendChild(row);
  container.appendChild(countEl);
}

// ── Scrape Product from Active Tab ───────────────────────────────────
async function scrapeCurrentTab() {
  showState('loading');

  let tab;
  try {
    [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
  } catch (e) {
    showState('not-product');
    return;
  }

  const url = tab.url || '';
  const supportedDomains = ['alibaba.com', 'aliexpress.com'];
  const isSupported = supportedDomains.some(d => url.includes(d));

  if (!isSupported) {
    showState('not-product');
    return;
  }

  try {
    // Inject the scraper function directly into the page and get its return value.
    // This avoids message-passing (which fails if the content script isn't loaded).
    const injection = await chrome.scripting.executeScript({
      target: { tabId: tab.id },
      func: scrapeInPage,
    });

    const response = injection && injection[0] ? injection[0].result : null;

    if (!response || !response.title) {
      showState('not-product');
      return;
    }

    scrapedData = response;

    // Populate form
    document.getElementById('f-title').value       = response.title || '';
    document.getElementById('f-description').value = response.description || '';
    document.getElementById('f-price').value       = response.price || '';

    renderImages(response.images || []);
    hideError();
    showState('product');

  } catch (e) {
    console.error(e);
    showState('not-product');
  }
}

// ── Send to WordPress ────────────────────────────────────────────────
async function importProduct() {
  const settings = await getSettings();
  if (!settings.wp_url || !settings.api_key) {
    showError('Settings-এ WordPress URL ও API Key দিন।');
    return;
  }

  const title       = document.getElementById('f-title').value.trim();
  const description = document.getElementById('f-description').value.trim();
  const price       = parseFloat(document.getElementById('f-price').value) || 0;
  const status      = document.getElementById('f-status').value;
  const importImgs  = document.getElementById('f-import-images').checked;

  if (!title) {
    showError('Product Title দেওয়া আবশ্যক।');
    return;
  }

  // Get selected (non-errored) images
  const images = Array.from(
    document.querySelectorAll('.thumb.selected')
  ).map(img => img.src).filter(Boolean);

  const btn = document.getElementById('btn-import');
  btn.disabled = true;
  btn.textContent = '⏳ Import হচ্ছে...';
  hideError();

  try {
    const endpoint = settings.wp_url.replace(/\/$/, '') + '/wp-json/alibaba-importer/v1/import';

    const res = await fetch(endpoint, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Alibaba-Key': settings.api_key,
      },
      body: JSON.stringify({
        title,
        description,
        price,
        images,
        source_url:    scrapedData?.url || '',
        status,
        import_images: importImgs,
      }),
    });

    const json = await res.json();

    if (!res.ok || !json.success) {
      const msg = json.message || json.data?.message || `HTTP ${res.status}`;
      showError('Import ব্যর্থ: ' + msg);
      btn.disabled = false;
      btn.textContent = '⬇️ WooCommerce-এ Import করুন';
      return;
    }

    // Success
    document.getElementById('success-title').textContent = json.title || title;
    document.getElementById('edit-link').href = json.edit_url || '#';
    document.getElementById('view-link').href = json.view_url || '#';
    showState('success');

  } catch (e) {
    showError('Connection error: ' + e.message + ' — WordPress URL চেক করুন।');
    btn.disabled = false;
    btn.textContent = '⬇️ WooCommerce-এ Import করুন';
  }
}

// ── Init ─────────────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', async () => {
  const settings = await getSettings();

  // Show site label in header
  if (settings.wp_url) {
    try {
      const urlObj = new URL(settings.wp_url);
      document.getElementById('site-label').textContent = '→ ' + urlObj.hostname;
    } catch (e) {
      document.getElementById('site-label').textContent = settings.wp_url;
    }
  } else {
    document.getElementById('site-label').textContent = 'Settings দিন →';
  }

  if (!settings.wp_url || !settings.api_key) {
    showState('not-configured');
    return;
  }

  await scrapeCurrentTab();

  // Button bindings
  document.getElementById('btn-import').addEventListener('click', importProduct);

  document.getElementById('btn-rescrape').addEventListener('click', () => {
    scrapeCurrentTab();
  });

  document.getElementById('btn-import-another').addEventListener('click', () => {
    scrapedData = null;
    scrapeCurrentTab();
  });

  document.getElementById('open-settings').addEventListener('click', () => {
    chrome.runtime.openOptionsPage();
  });

  document.getElementById('btn-go-settings')?.addEventListener('click', () => {
    chrome.runtime.openOptionsPage();
  });
});
