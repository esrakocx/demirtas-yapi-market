export function toBaseQuantity(qty, fromUnit, baseUnit, altUnit, factor) {
  const f = (fromUnit || baseUnit || '').toUpperCase();
  const b = (baseUnit || '').toUpperCase();
  const a = altUnit ? altUnit.toUpperCase() : null;
  const k = Number(factor || 1);

  if (f === b) return qty;
  if (b === 'KG' && f === 'TON') return qty * 1000;
  if (b === 'TON' && f === 'KG') return qty / 1000;
  if (b === 'TORBA' && a === 'KG' && f === 'TON') return (qty * 1000) / k;
  if (a && f === a) {
    if ((b === 'TORBA' && a === 'KG') || (b === 'KUTU' && a === 'ADET') || (b === 'PAKET' && a === 'ADET')) {
      return qty / k;
    }
    return qty * k;
  }
  return qty;
}

export function calculateOrderTotals(lines, generalDiscountPct = 0) {
  let grossTotal = 0;
  let lineDiscTotal = 0;
  const computed = lines.map((l) => {
    const baseQty = toBaseQuantity(
      Number(l.miktar),
      l.birim,
      l.product.birim,
      l.product.alt_birim,
      l.product.cevrim_katsayisi
    );
    const unitPrice = Number(l.product.satis_fiyati || 0);
    const gross = Math.round(baseQty * unitPrice * 100) / 100;
    const disc = Math.round(gross * (Number(l.satir_iskonto_orani || 0) / 100) * 100) / 100;
    const netAfterLine = Math.round((gross - disc) * 100) / 100;
    grossTotal += gross;
    lineDiscTotal += disc;
    return { ...l, baseQty, netAfterLine, vatRate: Number(l.product.kdv_orani || 20) };
  });

  const subAfterLine = computed.reduce((s, l) => s + l.netAfterLine, 0);
  const genDiscTotal = Math.round(subAfterLine * (Number(generalDiscountPct || 0) / 100) * 100) / 100;
  let vatTotal = 0;
  computed.forEach((l) => {
    const genShare = subAfterLine > 0 ? (l.netAfterLine / subAfterLine) * genDiscTotal : 0;
    const matrah = Math.round((l.netAfterLine - genShare) * 100) / 100;
    vatTotal += Math.round(matrah * (l.vatRate / 100) * 100) / 100;
  });

  const netMatrah = Math.round((subAfterLine - genDiscTotal) * 100) / 100;
  return {
    ara_toplam: Math.round(grossTotal * 100) / 100,
    iskonto_toplam: Math.round((lineDiscTotal + genDiscTotal) * 100) / 100,
    kdv_toplam: Math.round(vatTotal * 100) / 100,
    genel_toplam: Math.round((netMatrah + vatTotal) * 100) / 100,
  };
}
