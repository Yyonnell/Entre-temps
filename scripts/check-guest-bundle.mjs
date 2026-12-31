// T10 : le bundle de la carte (point d'entrée invité et tous ses imports) ne
// contient aucun code ni libellé de l'administration. À lancer après `npm run build`.
import { readFileSync } from 'node:fs';

const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
const entry = 'resources/ts/guest/main.tsx';
const forbidden = ['gestion/api/statistiques', 'Fiches à compléter', '/gestion', 'card-links', 'AccessPage', 'Révoquer', 'Renouveler', 'qr.svg', 'repurchase', 'price', 'supplier', 'collection/bottles', 'Marquer terminée', 'acquisitions', 'confirm_duplicate', 'approve_media', 'Vérifier et appliquer', 'marketPriceChf', 'Annuler cet import', 'passkeys', 'SecurityPage', 'clé d’accès', 'GuestsPage', 'Effacer cet invité', 'gestion/api/invites', 'gestion/api/avis', 'Avis invités'];

// « Se déconnecter » seul est de la gestion ; Mon carnet dit « Se déconnecter de cet appareil ».
const patterns = [/Se déconnecter(?! de cet appareil)/];

const seen = new Set();
const files = [];
(function walk(key) {
  if (seen.has(key)) return;
  seen.add(key);
  const chunk = manifest[key];
  if (!chunk) throw new Error(`Entrée absente du manifeste : ${key}`);
  files.push(chunk.file, ...(chunk.css ?? []));
  (chunk.imports ?? []).forEach(walk);
})(entry);

const leaks = [];
for (const file of files) {
  const content = readFileSync(`public/build/${file}`, 'utf8');
  for (const needle of forbidden) if (content.includes(needle)) leaks.push(`${file} contient « ${needle} »`);
  for (const p of patterns) if (p.test(content)) leaks.push(`${file} contient ${p}`);
}

if (leaks.length) {
  console.error('Fuite de code d’administration dans le bundle invité :\n' + leaks.join('\n'));
  process.exit(1);
}
console.log(`Bundle invité vérifié (${files.length} fichiers) : aucun élément d’administration.`);
