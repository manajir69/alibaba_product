// Content script — Alibaba product page scraper
// Tested against live Alibaba.com product pages

chrome.runtime.onMessage.addListener((request, sender, sendResponse) => {
  if (request.action === 'scrape') {
    sendResponse(scrapeProduct());
  }
  return true;
});

function scrapeProduct() {
  const data = {
    title: '',
    description: '',
    price: '',
    images: [],
    url: window.location.href,
    site: window.location.hostname,
  };

  // ── 1. Title — h1 works reliably on Alibaba ──────────────────────
  const h1 = document.querySelector('h1');
  if (h1) {
    data.title = h1.innerText.trim()
      .replace(/\s*[-|–]\s*Alibaba\.com.*$/i, '')
      .replace(/\s*[-|–]\s*AliExpress\.com.*$/i, '')
      .trim();
  }

  // Fallback: page title
  if (!data.title) {
    data.title = document.title
      .replace(/\s*-\s*Buy\s+.*?on\s+Alibaba\.com.*$/i, '')
      .replace(/\s*\|\s*Alibaba\.com.*$/i, '')
      .trim();
  }

  // ── 2. Description — OG meta or description meta ─────────────────
  data.description = meta('og:description') || meta('description') || '';

  // ── 3. Images from window.detailData (Alibaba's JS global) ───────
  // Alibaba stores ALL product data in window.detailData
  try {
    if (window.detailData) {
      const raw = JSON.stringify(window.detailData);

      // Extract sc04.alicdn.com/kf/ image URLs (actual product photos)
      // These look like: sc04.alicdn.com/kf/Habc123.jpg or sc04.alicdn.com/kf/Habc123.jpg_120x120.jpg
      const matches = raw.match(/https?:\/\/sc\d+\.alicdn\.com\/kf\/[A-Za-z0-9_]+\.jpg/gi) || [];

      const baseUrls = new Set();
      matches.forEach(url => {
        // Remove thumbnail size suffix like _120x120.jpg → keep base .jpg
        const base = url.replace(/_\d+x\d+\.jpg$/i, '');
        baseUrls.add(base);
      });

      data.images = [...baseUrls].slice(0, 10);

      // Price — detailData has tiered prices, take the first (highest MOQ) as cost
      if (!data.price) {
        const priceMatch = raw.match(/"price"\s*:\s*"?([\d.]+)"?/);
        if (priceMatch) data.price = priceMatch[1];
      }
    }
  } catch (e) {}

  // ── 4. Image fallback: DOM scan for sc04 alicdn images ───────────
  if (data.images.length === 0) {
    const seen = new Set();
    document.querySelectorAll('img').forEach(img => {
      const src = img.src || img.dataset.src || '';
      if (!src.includes('sc') || !src.includes('alicdn.com/kf/')) return;
      const base = src.split('?')[0].replace(/_\d+x\d+\.jpg$/i, '');
      if (!seen.has(base) && seen.size < 10) { seen.add(base); data.images.push(base); }
    });
  }

  // ── 5. OG image as final fallback ────────────────────────────────
  if (data.images.length === 0) {
    const ogImg = meta('og:image');
    if (ogImg) data.images.push(ogImg);
  }

  // ── 6. Price fallback — DOM text ─────────────────────────────────
  if (!data.price) {
    const priceEl = document.querySelector(
      '.price-range, .product-price-value, [class*="price-value"], [class*="price--"]'
    );
    if (priceEl) {
      const m = priceEl.innerText.replace(/,/g, '').match(/[\d.]+/);
      if (m) data.price = m[0];
    }
  }

  // ── 7. Deduplicate images ─────────────────────────────────────────
  data.images = [...new Set(data.images)].filter(Boolean);

  return data;
}

function meta(name) {
  const el = document.querySelector(`meta[property="${name}"], meta[name="${name}"]`);
  return el ? (el.content || '').trim() : '';
}
