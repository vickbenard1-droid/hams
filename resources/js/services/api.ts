export async function hamsApi<T = any>(
  path: string,
  method: string = 'GET',
  body?: unknown,
  extraHeaders: Record<string, string> = {}
): Promise<T> {
  const token = localStorage.getItem('hams_token') || '';
  const res = await fetch(`/api/v1${path}`, {
    method,
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...extraHeaders,
    },
    ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
  });

  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    throw new Error(data?.error?.message || data?.message || `HTTP ${res.status}`);
  }
  return data as T;
}
