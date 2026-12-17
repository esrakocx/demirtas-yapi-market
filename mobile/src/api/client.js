export async function apiRequest(baseUrl, path, { method = 'GET', token = null, body = null } = {}) {
  const cleanBase = baseUrl.replace(/\/+$/, '');
  const headers = { 'Content-Type': 'application/json' };
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 8000);

  try {
    const res = await fetch(`${cleanBase}${path}`, {
      method,
      headers,
      body: body ? JSON.stringify(body) : undefined,
      signal: controller.signal,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      throw new Error(data.error || `Sunucu hatası (${res.status})`);
    }
    return data;
  } finally {
    clearTimeout(timer);
  }
}
