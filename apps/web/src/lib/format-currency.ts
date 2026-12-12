export function formatBdt(amount: number | string | null | undefined, currency = 'BDT'): string {
  const numeric = Number(amount ?? 0);
  const safe = Number.isFinite(numeric) ? numeric : 0;
  const formatted = Math.abs(safe).toLocaleString('en-BD', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
  const code = String(currency || 'BDT').toUpperCase();
  if (code === 'BDT') {
    return safe < 0 ? `-৳${formatted}` : `৳${formatted}`;
  }
  return `${code} ${safe < 0 ? '-' : ''}${formatted}`;
}
