import React, { useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  FlatList,
  SafeAreaView,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from 'react-native';
import NetInfo from '@react-native-community/netinfo';
import * as Crypto from 'expo-crypto';
import { StatusBar } from 'expo-status-bar';
import { apiRequest } from './src/api/client';
import {
  clearAuth,
  enqueueOfflineOrder,
  loadApiUrl,
  loadAuth,
  loadCatalogCache,
  loadOfflineQueue,
  saveApiUrl,
  saveAuth,
  saveCatalogCache,
  saveOfflineQueue,
} from './src/storage/offlineStore';
import { calculateOrderTotals } from './src/utils/calc';

const fmt = (n) => `${Number(n || 0).toLocaleString('tr-TR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} TL`;

export default function App() {
  const [apiUrl, setApiUrl] = useState('https://demirtas-yapi-market-esrakocx.fly.dev');
  const [auth, setAuth] = useState(null);
  const [username, setUsername] = useState('satisci');
  const [password, setPassword] = useState('Satis123!');
  const [isOnline, setIsOnline] = useState(true);
  const [loading, setLoading] = useState(false);

  const [tab, setTab] = useState('customers'); // customers | order | queue
  const [catalog, setCatalog] = useState({ customers: [], products: [], warehouses: [], cached_at: null });
  const [queue, setQueue] = useState([]);
  const [search, setSearch] = useState('');

  // Order builder state
  const [selectedCustomer, setSelectedCustomer] = useState(null);
  const [selectedWarehouseId, setSelectedWarehouseId] = useState(1);
  const [generalDiscount, setGeneralDiscount] = useState('0');
  const [cartLines, setCartLines] = useState([]);
  const [productSearch, setProductSearch] = useState('');

  useEffect(() => {
    (async () => {
      const [savedUrl, savedAuth, cached, q] = await Promise.all([
        loadApiUrl(),
        loadAuth(),
        loadCatalogCache(),
        loadOfflineQueue(),
      ]);
      setApiUrl(savedUrl);
      if (savedAuth) setAuth(savedAuth);
      setCatalog(cached);
      setQueue(q);
      if (cached.warehouses?.length) setSelectedWarehouseId(cached.warehouses[0].id);
    })();

    const unsub = NetInfo.addEventListener((state) => {
      const online = Boolean(state.isConnected && state.isInternetReachable !== false);
      setIsOnline(online);
    });
    return () => unsub();
  }, []);

  // Auto-sync offline queue whenever connection returns and user is logged in
  useEffect(() => {
    if (isOnline && auth?.token && queue.some((q) => q.sync_status === 'pending')) {
      syncPendingOrders(true);
    }
  }, [isOnline, auth]);

  const handleLogin = async () => {
    setLoading(true);
    try {
      await saveApiUrl(apiUrl.trim());
      const res = await apiRequest(apiUrl.trim(), '/api/v1/login', {
        method: 'POST',
        body: { username, password },
      });
      await saveAuth(res);
      setAuth(res);
      await refreshCatalog(res.token, apiUrl.trim());
    } catch (e) {
      Alert.alert('Giriş Hatası', e.message);
    } finally {
      setLoading(false);
    }
  };

  const refreshCatalog = async (tokenOverride = null, urlOverride = null) => {
    const t = tokenOverride || auth?.token;
    const u = urlOverride || apiUrl;
    if (!t) return;
    setLoading(true);
    try {
      const data = await apiRequest(u, '/api/v1/sync', { token: t });
      await saveCatalogCache(data);
      setCatalog(data);
      if (data.warehouses?.length) setSelectedWarehouseId(data.warehouses[0].id);
    } catch (e) {
      Alert.alert('Çevrimdışı Mod', 'Sunucuya ulaşılamadı. Önbellekteki veriler kullanılıyor.');
    } finally {
      setLoading(false);
    }
  };

  const addProductToCart = (product) => {
    if (cartLines.some((l) => l.product.id === product.id)) return;
    setCartLines((prev) => [
      ...prev,
      { product, miktar: '1', birim: product.birim, satir_iskonto_orani: '0' },
    ]);
  };

  const updateCartLine = (productId, field, value) => {
    setCartLines((prev) =>
      prev.map((l) => (l.product.id === productId ? { ...l, [field]: value } : l))
    );
  };

  const submitOrder = async () => {
    if (!selectedCustomer) {
      Alert.alert('Eksik', 'Önce müşteri seçin.');
      return;
    }
    if (['konkordato', 'kapali'].includes(selectedCustomer.durum)) {
      Alert.alert('Blokeli Cari', `Bu cari "${selectedCustomer.durum}" durumunda olduğu için sipariş girilemez.`);
      return;
    }
    const validLines = cartLines.filter((l) => Number(l.miktar) > 0);
    if (!validLines.length) {
      Alert.alert('Eksik', 'En az bir ürün ve miktar girin.');
      return;
    }

    const clientUuid = Crypto.randomUUID();
    const totals = calculateOrderTotals(validLines, Number(generalDiscount || 0));
    const payload = {
      client_uuid: clientUuid,
      cari_id: selectedCustomer.id,
      customer_name: selectedCustomer.unvan,
      warehouse_id: selectedWarehouseId,
      genel_iskonto_orani: Number(generalDiscount || 0),
      siparis_tarihi: new Date().toISOString().slice(0, 10),
      estimated_total: totals.genel_toplam,
      lines: validLines.map((l) => ({
        urun_id: l.product.id,
        miktar: Number(l.miktar),
        birim: l.birim,
        satir_iskonto_orani: Number(l.satir_iskonto_orani || 0),
      })),
      created_at: new Date().toISOString(),
      sync_status: 'pending',
    };

    if (isOnline) {
      setLoading(true);
      try {
        const res = await apiRequest(apiUrl, '/api/v1/orders', {
          method: 'POST',
          token: auth.token,
          body: payload,
        });
        const syncedItem = { ...payload, sync_status: 'synced', siparis_no: res.order.siparis_no, durum: res.order.durum };
        const nextQ = await enqueueOfflineOrder(syncedItem);
        setQueue(nextQ);
        setCartLines([]);
        Alert.alert(
          'Sipariş Gönderildi',
          `${res.order.siparis_no}\nDurum: ${res.order.durum === 'patron_onayi_bekliyor' ? 'Risk limiti aşıldı — Patron Onayında' : 'Onaylı'}`
        );
        setTab('queue');
        return;
      } catch (_err) {
        // Network dropped mid-request: fall through to offline queue!
      } finally {
        setLoading(false);
      }
    }

    const nextQ = await enqueueOfflineOrder(payload);
    setQueue(nextQ);
    setCartLines([]);
    Alert.alert('Çevrimdışı Kaydedildi', 'İnternet yok. Sipariş yerel kuyruğa alındı; bağlantı gelince otomatik gönderilecek.');
    setTab('queue');
  };

  const syncPendingOrders = async (silent = false) => {
    const pending = queue.filter((q) => q.sync_status === 'pending');
    if (!pending.length) {
      if (!silent) Alert.alert('Bilgi', 'Gönderilmeyi bekleyen sipariş yok.');
      return;
    }
    setLoading(true);
    try {
      const res = await apiRequest(apiUrl, '/api/v1/orders/sync-batch', {
        method: 'POST',
        token: auth.token,
        body: { orders: pending },
      });
      const resultMap = {};
      (res.results || []).forEach((r) => {
        resultMap[r.client_uuid] = r;
      });
      const updated = queue.map((item) => {
        const r = resultMap[item.client_uuid];
        if (!r) return item;
        if (r.ok) {
          return { ...item, sync_status: 'synced', siparis_no: r.siparis_no, durum: r.durum, error: null };
        }
        return { ...item, sync_status: 'error', error: r.error };
      });
      await saveOfflineQueue(updated);
      setQueue(updated);
      if (!silent) Alert.alert('Senkronizasyon Tamamlandı', `${pending.length} bekleyen sipariş işlendi.`);
    } catch (e) {
      if (!silent) Alert.alert('Bağlantı Yok', e.message);
    } finally {
      setLoading(false);
    }
  };

  if (!auth) {
    return (
      <SafeAreaView style={styles.container}>
        <StatusBar style="light" />
        <View style={styles.loginBox}>
          <Text style={styles.brandTitle}>Demirtaş Yapı Market</Text>
          <Text style={styles.brandSub}>Saha Satış Mobil Uygulaması (Offline-First)</Text>

          <Text style={styles.label}>Sunucu API Adresi</Text>
          <TextInput style={styles.input} value={apiUrl} onChangeText={setApiUrl} autoCapitalize="none" />

          <Text style={styles.label}>Kullanıcı Adı</Text>
          <TextInput style={styles.input} value={username} onChangeText={setUsername} autoCapitalize="none" />

          <Text style={styles.label}>Parola</Text>
          <TextInput style={styles.input} value={password} onChangeText={setPassword} secureTextEntry />

          <TouchableOpacity style={styles.primaryBtn} onPress={handleLogin} disabled={loading}>
            {loading ? <ActivityIndicator color="#111827" /> : <Text style={styles.primaryBtnText}>Giriş Yap & Verileri İndir</Text>}
          </TouchableOpacity>
        </View>
      </SafeAreaView>
    );
  }

  const filteredCustomers = (catalog.customers || []).filter((c) =>
    `${c.cari_kodu} ${c.unvan}`.toLowerCase().includes(search.toLowerCase())
  );
  const filteredProducts = (catalog.products || []).filter((p) =>
    `${p.stok_kodu} ${p.urun_adi}`.toLowerCase().includes(productSearch.toLowerCase())
  ).slice(0, 25);
  const previewTotals = cartLines.length ? calculateOrderTotals(cartLines, Number(generalDiscount || 0)) : null;

  return (
    <SafeAreaView style={styles.container}>
      <StatusBar style="light" />
      <View style={styles.header}>
        <View>
          <Text style={styles.headerTitle}>Demirtaş Saha Satış</Text>
          <Text style={styles.headerSub}>
            {auth.user.full_name} • {isOnline ? 'Çevrimiçi' : 'ÇEVRİMDIŞI MOD'}
          </Text>
        </View>
        <View style={{ flexDirection: 'row', gap: 8 }}>
          <TouchableOpacity style={styles.smallBtn} onPress={() => refreshCatalog()}>
            <Text style={styles.smallBtnText}>Yenile</Text>
          </TouchableOpacity>
          <TouchableOpacity
            style={[styles.smallBtn, { backgroundColor: '#334155' }]}
            onPress={async () => { await clearAuth(); setAuth(null); }}
          >
            <Text style={[styles.smallBtnText, { color: '#fff' }]}>Çıkış</Text>
          </TouchableOpacity>
        </View>
      </View>

      <View style={styles.tabs}>
        <TouchableOpacity style={[styles.tab, tab === 'customers' && styles.tabActive]} onPress={() => setTab('customers')}>
          <Text style={styles.tabText}>Müşteriler ({catalog.customers?.length || 0})</Text>
        </TouchableOpacity>
        <TouchableOpacity style={[styles.tab, tab === 'order' && styles.tabActive]} onPress={() => setTab('order')}>
          <Text style={styles.tabText}>Sipariş ({cartLines.length})</Text>
        </TouchableOpacity>
        <TouchableOpacity style={[styles.tab, tab === 'queue' && styles.tabActive]} onPress={() => setTab('queue')}>
          <Text style={styles.tabText}>Kuyruk ({queue.filter((q) => q.sync_status === 'pending').length})</Text>
        </TouchableOpacity>
      </View>

      {tab === 'customers' && (
        <View style={styles.body}>
          <TextInput
            style={styles.input}
            placeholder="Müşteri ara (ünvan veya kod)..."
            value={search}
            onChangeText={setSearch}
          />
          <FlatList
            data={filteredCustomers}
            keyExtractor={(item) => String(item.id)}
            renderItem={({ item }) => {
              const limitExceeded = item.limit_asildi;
              const blocked = ['konkordato', 'kapali'].includes(item.durum);
              return (
                <TouchableOpacity
                  style={[styles.card, blocked && { borderColor: '#dc2626', borderWidth: 1 }]}
                  onPress={() => {
                    setSelectedCustomer(item);
                    setTab('order');
                  }}
                >
                  <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
                    <Text style={styles.cardTitle}>{item.unvan}</Text>
                    <Text style={[styles.badge, blocked || limitExceeded ? styles.badgeRed : styles.badgeGreen]}>
                      {blocked ? item.durum.toUpperCase() : limitExceeded ? 'RİSK AŞILDI' : 'UYGUN'}
                    </Text>
                  </View>
                  <Text style={styles.cardMeta}>Kod: {item.cari_kodu} • Bakiye: {fmt(item.bakiye_try)}</Text>
                  <Text style={styles.cardMeta}>
                    Risk: {fmt(item.kullanilan_risk)} / {item.risk_limiti != null ? fmt(item.risk_limiti) : 'Limitsiz'}
                  </Text>
                </TouchableOpacity>
              );
            }}
          />
        </View>
      )}

      {tab === 'order' && (
        <ScrollView style={styles.body}>
          {selectedCustomer ? (
            <View style={styles.card}>
              <Text style={styles.cardTitle}>Seçili Müşteri: {selectedCustomer.unvan}</Text>
              <Text style={styles.cardMeta}>
                Bakiye: {fmt(selectedCustomer.bakiye_try)} | Limit: {selectedCustomer.risk_limiti != null ? fmt(selectedCustomer.risk_limiti) : 'Limitsiz'}
              </Text>
            </View>
          ) : (
            <View style={styles.card}><Text>Lütfen Müşteriler sekmesinden bir müşteri seçin.</Text></View>
          )}

          <Text style={styles.label}>Ürün Ekle</Text>
          <TextInput
            style={styles.input}
            placeholder="Stok kodu veya ürün adı yazın..."
            value={productSearch}
            onChangeText={setProductSearch}
          />
          {filteredProducts.map((p) => (
            <TouchableOpacity key={p.id} style={styles.productRow} onPress={() => addProductToCart(p)}>
              <View style={{ flex: 1 }}>
                <Text style={{ fontWeight: '600' }}>{p.stok_kodu} — {p.urun_adi}</Text>
                <Text style={styles.cardMeta}>Stok: {p.toplam_stok} {p.birim} • {fmt(p.satis_fiyati)} (+%{p.kdv_orani} KDV)</Text>
              </View>
              <Text style={{ color: '#0f213d', fontWeight: '700' }}>+ Ekle</Text>
            </TouchableOpacity>
          ))}

          {cartLines.length > 0 && (
            <View style={[styles.card, { marginTop: 12 }]}>
              <Text style={styles.cardTitle}>Sepet</Text>
              {cartLines.map((l) => (
                <View key={l.product.id} style={{ paddingVertical: 8, borderBottomWidth: 1, borderColor: '#e2e8f0' }}>
                  <Text style={{ fontWeight: '600' }}>{l.product.urun_adi}</Text>
                  <View style={{ flexDirection: 'row', gap: 8, marginTop: 6 }}>
                    <TextInput
                      style={[styles.input, { flex: 1, marginBottom: 0 }]}
                      keyboardType="numeric"
                      value={l.miktar}
                      onChangeText={(v) => updateCartLine(l.product.id, 'miktar', v)}
                      placeholder="Miktar"
                    />
                    <TextInput
                      style={[styles.input, { flex: 1, marginBottom: 0 }]}
                      value={l.birim}
                      onChangeText={(v) => updateCartLine(l.product.id, 'birim', v)}
                      placeholder="Birim (TORBA/KG/TON)"
                    />
                    <TextInput
                      style={[styles.input, { width: 70, marginBottom: 0 }]}
                      keyboardType="numeric"
                      value={l.satir_iskonto_orani}
                      onChangeText={(v) => updateCartLine(l.product.id, 'satir_iskonto_orani', v)}
                      placeholder="İsk%"
                    />
                  </View>
                </View>
              ))}
              <Text style={styles.label}>Genel İskonto (%)</Text>
              <TextInput style={styles.input} keyboardType="numeric" value={generalDiscount} onChangeText={setGeneralDiscount} />
              {previewTotals && (
                <Text style={{ fontWeight: '700', fontSize: 16, marginVertical: 8 }}>
                  Tahmini Genel Toplam: {fmt(previewTotals.genel_toplam)} (KDV: {fmt(previewTotals.kdv_toplam)})
                </Text>
              )}
              <TouchableOpacity style={styles.primaryBtn} onPress={submitOrder} disabled={loading}>
                <Text style={styles.primaryBtnText}>
                  {isOnline ? 'Siparişi Gönder' : 'Çevrimdışı Kuyruğa Kaydet'}
                </Text>
              </TouchableOpacity>
            </View>
          )}
        </ScrollView>
      )}

      {tab === 'queue' && (
        <View style={styles.body}>
          <TouchableOpacity style={[styles.primaryBtn, { marginBottom: 12 }]} onPress={() => syncPendingOrders(false)}>
            <Text style={styles.primaryBtnText}>Bekleyen Siparişleri Senkronize Et</Text>
          </TouchableOpacity>
          <FlatList
            data={queue}
            keyExtractor={(item) => item.client_uuid}
            renderItem={({ item }) => (
              <View style={styles.card}>
                <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
                  <Text style={styles.cardTitle}>{item.customer_name}</Text>
                  <Text style={[styles.badge, item.sync_status === 'synced' ? styles.badgeGreen : item.sync_status === 'error' ? styles.badgeRed : styles.badgeAmber]}>
                    {item.sync_status === 'synced' ? `GÖNDERİLDİ (${item.siparis_no})` : item.sync_status === 'error' ? 'HATA' : 'BEKLİYOR'}
                  </Text>
                </View>
                <Text style={styles.cardMeta}>Tutar: {fmt(item.estimated_total)} • Kalem: {item.lines.length}</Text>
                <Text style={styles.cardMeta}>UUID: {item.client_uuid.slice(0, 12)}...</Text>
                {item.error && <Text style={{ color: '#dc2626', marginTop: 4 }}>{item.error}</Text>}
              </View>
            )}
          />
        </View>
      )}
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: '#f4f6f9' },
  loginBox: { padding: 24, marginTop: 40 },
  brandTitle: { fontSize: 26, fontWeight: '800', color: '#0f213d' },
  brandSub: { color: '#64748b', marginBottom: 24 },
  header: { backgroundColor: '#0f213d', padding: 16, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  headerTitle: { color: '#fff', fontSize: 18, fontWeight: '700' },
  headerSub: { color: '#cbd5e1', fontSize: 12 },
  tabs: { flexDirection: 'row', backgroundColor: '#1a3258' },
  tab: { flex: 1, paddingVertical: 11, alignItems: 'center' },
  tabActive: { borderBottomWidth: 3, borderBottomColor: '#f59e0b' },
  tabText: { color: '#fff', fontWeight: '600', fontSize: 13 },
  body: { flex: 1, padding: 14 },
  label: { fontSize: 12, fontWeight: '600', color: '#475569', marginBottom: 4 },
  input: { backgroundColor: '#fff', borderWidth: 1, borderColor: '#cbd5e1', borderRadius: 8, padding: 10, marginBottom: 10 },
  primaryBtn: { backgroundColor: '#f59e0b', padding: 14, borderRadius: 8, alignItems: 'center' },
  primaryBtnText: { color: '#111827', fontWeight: '700', fontSize: 15 },
  smallBtn: { backgroundColor: '#f59e0b', paddingHorizontal: 10, paddingVertical: 6, borderRadius: 6 },
  smallBtnText: { fontWeight: '700', fontSize: 12, color: '#111827' },
  card: { backgroundColor: '#fff', padding: 12, borderRadius: 8, marginBottom: 10, borderWidth: 1, borderColor: '#e2e8f0' },
  cardTitle: { fontWeight: '700', fontSize: 14, color: '#0f213d', flex: 1 },
  cardMeta: { color: '#64748b', fontSize: 12, marginTop: 3 },
  productRow: { backgroundColor: '#fff', padding: 10, borderRadius: 8, marginBottom: 6, flexDirection: 'row', alignItems: 'center', borderWidth: 1, borderColor: '#e2e8f0' },
  badge: { fontSize: 10, fontWeight: '700', paddingHorizontal: 8, paddingVertical: 2, borderRadius: 999 },
  badgeGreen: { backgroundColor: '#dcfce7', color: '#166534' },
  badgeRed: { backgroundColor: '#fee2e2', color: '#991b1b' },
  badgeAmber: { backgroundColor: '#fef3c7', color: '#92400e' },
});
