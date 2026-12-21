import AsyncStorage from '@react-native-async-storage/async-storage';

const KEYS = {
  AUTH: '@demirtas/auth',
  API_URL: '@demirtas/api_url',
  CATALOG: '@demirtas/catalog_cache',
  QUEUE: '@demirtas/offline_orders',
};

export async function saveAuth(auth) {
  await AsyncStorage.setItem(KEYS.AUTH, JSON.stringify(auth));
}

export async function loadAuth() {
  const raw = await AsyncStorage.getItem(KEYS.AUTH);
  return raw ? JSON.parse(raw) : null;
}

export async function clearAuth() {
  await AsyncStorage.removeItem(KEYS.AUTH);
}

export async function saveApiUrl(url) {
  await AsyncStorage.setItem(KEYS.API_URL, url);
}

export async function loadApiUrl(fallback = 'https://demirtas-yapi-market-esrakocx.fly.dev') {
  const val = await AsyncStorage.getItem(KEYS.API_URL);
  return val || fallback;
}

export async function saveCatalogCache(data) {
  await AsyncStorage.setItem(KEYS.CATALOG, JSON.stringify({
    ...data,
    cached_at: new Date().toISOString(),
  }));
}

export async function loadCatalogCache() {
  const raw = await AsyncStorage.getItem(KEYS.CATALOG);
  return raw ? JSON.parse(raw) : { customers: [], products: [], warehouses: [], cached_at: null };
}

export async function loadOfflineQueue() {
  const raw = await AsyncStorage.getItem(KEYS.QUEUE);
  return raw ? JSON.parse(raw) : [];
}

export async function enqueueOfflineOrder(orderPayload) {
  const queue = await loadOfflineQueue();
  // Prevent duplicate client_uuid inside local queue too
  if (queue.some((q) => q.client_uuid === orderPayload.client_uuid)) {
    return queue;
  }
  const next = [orderPayload, ...queue];
  await AsyncStorage.setItem(KEYS.QUEUE, JSON.stringify(next));
  return next;
}

export async function saveOfflineQueue(queue) {
  await AsyncStorage.setItem(KEYS.QUEUE, JSON.stringify(queue));
}
