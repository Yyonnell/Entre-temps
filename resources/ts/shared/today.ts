/** Date du jour à Zurich (AAAA-MM-JJ), quel que soit le fuseau de l'appareil. */
export function todayInZurich(now = new Date()): string {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Zurich', year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
}
