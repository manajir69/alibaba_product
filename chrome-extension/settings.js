// Settings page script

const notice = document.getElementById('notice');

function showNotice(msg, type) {
  notice.textContent = msg;
  notice.className = 'notice ' + type;
}

// Load saved settings
chrome.storage.local.get(['wp_url', 'api_key'], (data) => {
  if (data.wp_url)  document.getElementById('wp-url').value  = data.wp_url;
  if (data.api_key) document.getElementById('api-key').value = data.api_key;
});

// Save
document.getElementById('btn-save').addEventListener('click', () => {
  const wpUrl  = document.getElementById('wp-url').value.trim().replace(/\/$/, '');
  const apiKey = document.getElementById('api-key').value.trim();

  if (!wpUrl || !apiKey) {
    showNotice('WordPress URL ও API Key উভয়ই দিন।', 'error');
    return;
  }

  try {
    new URL(wpUrl); // validate URL
  } catch (e) {
    showNotice('Valid URL দিন (https:// সহ)।', 'error');
    return;
  }

  chrome.storage.local.set({ wp_url: wpUrl, api_key: apiKey }, () => {
    showNotice('✅ Settings save হয়েছে!', 'success');
  });
});

// Test connection
document.getElementById('btn-test').addEventListener('click', async () => {
  const wpUrl  = document.getElementById('wp-url').value.trim().replace(/\/$/, '');
  const apiKey = document.getElementById('api-key').value.trim();

  if (!wpUrl || !apiKey) {
    showNotice('আগে Save করুন।', 'error');
    return;
  }

  const btn = document.getElementById('btn-test');
  btn.textContent = '⏳ Testing...';
  btn.disabled = true;
  notice.className = 'notice';

  try {
    const res = await fetch(wpUrl + '/wp-json/alibaba-importer/v1/ping', {
      headers: { 'X-Alibaba-Key': apiKey },
    });

    const json = await res.json();

    if (res.ok && json.ok) {
      showNotice('✅ Connection সফল! WordPress-এর সাথে connected।', 'success');
    } else {
      showNotice('❌ Connection ব্যর্থ। API Key চেক করুন। (' + res.status + ')', 'error');
    }
  } catch (e) {
    showNotice('❌ Connection error: ' + e.message + ' — WordPress URL চেক করুন।', 'error');
  }

  btn.textContent = '🔌 Connection Test';
  btn.disabled = false;
});
