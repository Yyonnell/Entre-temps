/**
 * Montant en francs, toujours sur une seule ligne : « 1'234.50 CHF », espaces insécables. Les centimes ronds sont gardés
 * pour que les colonnes s'alignent. À afficher dans `.amount` (sans retour à la ligne) partout où la place est comptée.
 */
export function chf(amount: number): string {
  return new Intl.NumberFormat('fr-CH', { style: 'currency', currency: 'CHF', currencyDisplay: 'code' }).format(amount).replace(/\s/g, '\u00a0');
}
