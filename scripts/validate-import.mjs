#!/usr/bin/env node
// Validation hors application d'un dossier d'import ETIF v1 (<nom>.etimport/).
// Usage : node scripts/validate-import.mjs <chemin/du/dossier.etimport>
// Contrôles : schémas JSON, cohérence interne, empreintes SHA-256, type réel des images,
// références (sources, médias dérivés), doublons internes au dossier.
// Les contrôles contre la base (doublons avec la collection existante) sont faits par l'application.
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import { basename, join, resolve } from 'node:path';
import Ajv2020 from 'ajv/dist/2020.js';
import addFormats from 'ajv-formats';
import manifestSchema from '../docs/import/schema/v1/manifest.schema.json' with { type: 'json' };
import notesSchema from '../docs/import/schema/v1/notes.schema.json' with { type: 'json' };
import recordSchema from '../docs/import/schema/v1/record.schema.json' with { type: 'json' };

const dir = process.argv[2] ? resolve(process.argv[2]) : null;
if (!dir || !existsSync(join(dir, 'manifest.json'))) {
    console.error('Usage : node scripts/validate-import.mjs <dossier.etimport> (manifest.json introuvable)');
    process.exit(2);
}

const ajv = new Ajv2020({ allErrors: true, strict: true, strictRequired: false, allowUnionTypes: true,
  // Décimaux binaires : 44.4 n’est pas un multiple « exact » de 0.1 en virgule flottante.
  multipleOfPrecision: 9,
});
addFormats(ajv);
// Schémas intégrés au script : la version autonome (scripts/build-validator.sh) n'a besoin d'aucun fichier ni paquet.
const validateManifest = ajv.compile(manifestSchema);
const validateRecord = ajv.compile(recordSchema);
const validateNotes = ajv.compile(notesSchema);

// Versions mineures lues par cet outil (et par l'application) : 1.0 à 1.2.
const SUPPORTED_MINOR = 2;
// ETIF 1.1 : catégories admises pour chaque caractéristique de type (miroir de App\Support\CategoryFields).
const TYPE_DETAIL_CATEGORIES = {
    whisky_style: ['whisky'], peat_level: ['whisky'], cask_strength: ['whisky'], non_chill_filtered: ['whisky'], natural_colour: ['whisky'],
    still_type: ['whisky', 'rhum', 'armagnac'], raw_material: ['rhum'], added_sugar: ['rhum'],
    gin_style: ['gin'], botanicals: ['gin', 'vermouths-et-aperitifs'],
    tequila_class: ['tequila'], mezcal_category: ['mezcal'], agave_species: ['tequila', 'mezcal'], agave_cooking: ['tequila', 'mezcal'], additive_free: ['tequila'],
    cru: ['cognac'], appellation: ['armagnac', 'calvados'], fruit: ['eaux-de-vie'], base_material: ['vodka'], base_spirit: ['liqueurs'],
    vermouth_style: ['vermouths-et-aperitifs'], base_wine: ['vermouths-et-aperitifs'], bitterness: ['vermouths-et-aperitifs'], sweetness: ['vermouths-et-aperitifs'],
};

const errors = [];
const warnings = [];
const err = (where, msg) => errors.push(`${where} : ${msg}`);
const warn = (where, msg) => warnings.push(`${where} : ${msg}`);
const sha256 = (path) => createHash('sha256').update(readFileSync(path)).digest('hex');
const readJson = (path, where) => {
    try {
        return JSON.parse(readFileSync(path, 'utf8'));
    } catch (e) {
        err(where, `JSON illisible (${e.message})`);
        return null;
    }
};
const schemaErrors = (where, validate) =>
    (validate.errors ?? []).forEach((e) => err(where, `${e.instancePath || '/'} ${e.message}${e.params?.allowedValues ? ' ' + JSON.stringify(e.params.allowedValues) : ''}`));

const sniffMime = (path) => {
    const b = readFileSync(path).subarray(0, 16);
    if (b[0] === 0xff && b[1] === 0xd8 && b[2] === 0xff) return 'image/jpeg';
    if (b.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]))) return 'image/png';
    if (b.toString('ascii', 0, 4) === 'RIFF' && b.toString('ascii', 8, 12) === 'WEBP') return 'image/webp';
    if (b.toString('ascii', 4, 8) === 'ftyp' && /^(heic|heix|mif1|msf1|hevc)$/.test(b.toString('ascii', 8, 12))) return 'image/heic';
    return null;
};
const norm = (s) =>
    (s ?? '')
        .toString()
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, ' ')
        .trim();

// 1. Manifeste
const manifest = readJson(join(dir, 'manifest.json'), 'manifest.json');
if (!manifest) finish();
if (!validateManifest(manifest)) schemaErrors('manifest.json', validateManifest);
// ETIF 1.1 : un dossier est soit un catalogue (fiches), soit des notes personnelles rattachées.
const kind = manifest.package_kind ?? 'catalogue';
const manifestMinor = Number((manifest.format_version ?? '1.0.0').split('.')[1]);
if (manifest.package_kind && manifestMinor < 1) err('manifest.json', 'package_kind réservé à ETIF 1.1');
if (kind === 'notes' && manifest.contains_private_data !== true) err('manifest.json', 'un dossier de notes contient des données privées : contains_private_data doit valoir true');
const noteTargets = new Map();

// 2. Fiches
const listed = new Set();
const identityKeys = new Map();
const mediaHashes = new Map();
let hasPrivate = false;

for (const entry of manifest.records ?? []) {
    const where = entry.file ?? '(fiche sans fichier)';
    if (listed.has(entry.record_id)) err('manifest.json', `record_id en double : ${entry.record_id}`);
    listed.add(entry.record_id);
    const folder = kind === 'notes' ? 'notes/' : 'records/';
    if (entry.file && !entry.file.startsWith(folder)) err(where, `dans un dossier « ${kind} », les fichiers sont sous ${folder}`);
    const path = join(dir, entry.file ?? '');
    if (!entry.file || !existsSync(path)) {
        err(where, 'fichier de fiche introuvable');
        continue;
    }
    if (basename(entry.file, '.json') !== entry.record_id) err(where, 'le nom du fichier doit être <record_id>.json');
    if (entry.sha256 && entry.sha256 !== sha256(path)) err(where, 'SHA-256 différent de celui du manifeste');

    const rec = readJson(path, where);
    if (!rec) continue;
    if (kind === 'notes') {
        checkNotes(rec, entry, where);
        continue;
    }
    if (!validateRecord(rec)) {
        schemaErrors(where, validateRecord);
        continue;
    }
    if (rec.record_id !== entry.record_id) err(where, 'record_id différent de celui du manifeste');
    if (rec.format_version.split('.')[0] !== manifest.format_version?.split('.')[0]) err(where, 'version majeure du format différente du manifeste');
    if (rec.private && Object.keys(rec.private).length) {
        hasPrivate = true;
        if (Number(rec.format_version.split('.')[1]) >= 1) err(where, 'ETIF 1.1 : les données personnelles (private) vont dans un dossier de notes séparé (package_kind = notes)');
        else warn(where, 'données personnelles dans une fiche de catalogue : à séparer dans un dossier de notes (ETIF 1.1)');
    }
    // Extensions x_… : ignorées à l'import. Une donnée privée (prix, fournisseur…) ne doit pas s'y cacher.
    for (const key of Object.keys(rec).filter((k) => k.startsWith('x_'))) {
        if (/price|prix|cost|paid|supplier|fournisseur|purchase|achat/i.test(key))
            err(where, `${key} : donnée privée dans une extension de catalogue ; à placer dans un dossier de notes (private.market_price_chf pour le prix du marché)`);
        else warn(where, `${key} : extension ignorée à l'import`);
    }

    // Références aux sources
    const sourceIds = new Set();
    for (const s of rec.sources) {
        if (sourceIds.has(s.id)) err(where, `source en double : ${s.id}`);
        sourceIds.add(s.id);
    }
    const refs = [];
    Object.entries(rec.axes ?? {}).forEach(([k, v]) => (v.source_ids ?? []).forEach((id) => refs.push([`axes.${k}`, id])));
    Object.entries(rec.provenance ?? {}).forEach(([k, v]) => (v.source_ids ?? []).forEach((id) => refs.push([`provenance.${k}`, id])));
    (rec.story?.source_ids ?? []).forEach((id) => refs.push(['story', id]));
    (rec.external_ratings ?? []).forEach((r, i) => refs.push([`external_ratings[${i}]`, r.source_id]));
    rec.media.forEach((m) => m.rights?.source_id && refs.push([`media.${m.id}.rights`, m.rights.source_id]));
    refs.forEach(([field, id]) => sourceIds.has(id) || err(where, `${field} cite une source inconnue (${id})`));
    sourceIds.forEach((id) => refs.some(([, r]) => r === id) || warn(where, `source ${id} jamais citée`));

    // ETIF 1.1 : versions lues, caractéristiques par type, valeurs propres à 1.1.
    const minor = Number(rec.format_version.split('.')[1]);
    if (minor > SUPPORTED_MINOR) err(where, `version ${rec.format_version} plus récente que celles lues (1.0 à 1.${SUPPORTED_MINOR})`);
    if (minor < 1) {
        if (['calvados', 'eaux-de-vie'].includes(rec.identity.category)) err(where, `catégorie ${rec.identity.category} réservée à ETIF 1.1`);
        if (rec.identity.type_details) err(where, 'identity.type_details réservé à ETIF 1.1');
        Object.entries(rec.axes ?? {}).forEach(([k, v]) => v.value === 0 && err(where, `axes.${k} : la valeur 0 (absent) est réservée à ETIF 1.1`));
        (rec.private?.ratings ?? []).forEach((r, i) => r.value_for_money_10 != null && err(where, `private.ratings[${i}].value_for_money_10 réservé à ETIF 1.1`));
    }
    if (minor < 2 && rec.identity.category === 'vermouths-et-aperitifs') err(where, 'catégorie vermouths-et-aperitifs réservée à ETIF 1.2');
    for (const key of Object.keys(rec.identity.type_details ?? {})) {
        const allowed = TYPE_DETAIL_CATEGORIES[key] ?? [];
        if (!allowed.includes(rec.identity.category)) err(where, `identity.type_details.${key} n'est pas admis pour la catégorie ${rec.identity.category}`);
    }
    const app = rec.identity.type_details?.appellation;
    if (app && !(rec.identity.category === 'calvados' ? ['calvados', 'pays_d_auge', 'domfrontais'] : ['bas_armagnac', 'tenareze', 'haut_armagnac', 'armagnac']).includes(app))
        err(where, `appellation ${app} incohérente avec la catégorie ${rec.identity.category}`);
    if (rec.identity.type_details?.still_type === 'mixed' && rec.identity.category === 'armagnac') err(where, 'still_type mixed non admis pour l’armagnac');
    (rec.private?.ratings ?? []).forEach((r, i) => {
        if (r.value_for_money != null) warn(where, `private.ratings[${i}].value_for_money (1 à 5) est obsolète : préférer value_for_money_10`);
        if (r.value_for_money != null && r.value_for_money_10 != null) err(where, `private.ratings[${i}] : ne donner qu'une seule des deux notes qualité-prix`);
    });

    // Règles métier
    (rec.external_ratings ?? []).forEach((r, i) => r.score > r.scale_max && err(where, `external_ratings[${i}] : note supérieure à l'échelle`));
    if (rec.identity.age_years != null && rec.identity.vintage != null && rec.identity.bottled_year != null && rec.identity.bottled_year - rec.identity.vintage < rec.identity.age_years)
        warn(where, 'âge incohérent avec millésime et année de mise en bouteille');
    if (rec.collection.status === 'finished' && rec.collection.publish_on_validation) warn(where, 'bouteille terminée : elle ne sera pas publiée sur la carte');
    for (const [i, r] of (rec.private?.ratings ?? []).entries()) {
        const d = r.detail_20;
        if (d && r.score_100 != null && ['nez', 'bouche', 'finale', 'equilibre', 'plaisir'].every((k) => d[k] != null)) {
            const sum = d.nez + d.bouche + d.finale + d.equilibre + d.plaisir;
            if (Math.abs(sum - r.score_100) > 1) warn(where, `private.ratings[${i}] : détail (${sum}) ≠ note sur 100 (${r.score_100})`);
        }
    }

    // Médias
    const mediaIds = new Map();
    for (const m of rec.media) {
        const mw = `${where} › ${m.id}`;
        if (mediaIds.has(m.id)) err(mw, 'id de média en double');
        mediaIds.set(m.id, m);
        if (!m.file.startsWith(`media/${rec.record_id}/`)) err(mw, `le fichier doit être sous media/${rec.record_id}/`);
        const mp = join(dir, m.file);
        if (!existsSync(mp)) {
            err(mw, `fichier introuvable (${m.file})`);
            continue;
        }
        if (sha256(mp) !== m.sha256) err(mw, 'SHA-256 incorrect');
        if (m.bytes != null && statSync(mp).size !== m.bytes) err(mw, 'taille en octets incorrecte');
        const real = sniffMime(mp);
        if (real !== m.mime) err(mw, `type réel ${real ?? 'inconnu'} ≠ type déclaré ${m.mime}`);
        if (mediaHashes.has(m.sha256) && mediaHashes.get(m.sha256) !== rec.record_id) warn(mw, `image identique à une image de ${mediaHashes.get(m.sha256)} (doublon possible)`);
        mediaHashes.set(m.sha256, rec.record_id);
        if (m.kind === 'harmonized' && rec.prepared_by?.tool === 'chatgpt' && m.processing?.method !== 'generative_edit')
            warn(mw, 'visuel harmonisé par ChatGPT : à déclarer generative_edit (image régénérée)');
        if (m.processing?.method === 'generative_edit') warn(mw, 'retouche générative : contrôle visuel renforcé requis (étiquette, forme, couleurs)');
        if (m.processing?.checks && Object.values(m.processing.checks).includes(false)) warn(mw, 'au moins un contrôle visuel a échoué');
    }
    for (const m of rec.media) {
        if (!m.derived_from) continue;
        const src = mediaIds.get(m.derived_from);
        if (!src) err(`${where} › ${m.id}`, `derived_from inconnu (${m.derived_from})`);
        else if (src.kind === 'harmonized') err(`${where} › ${m.id}`, 'derived_from doit désigner un original, pas un visuel harmonisé');
    }
    const primaries = rec.media.filter((m) => m.kind === 'harmonized' && m.primary);
    if (primaries.length > 1) err(where, 'plusieurs visuels harmonisés marqués primary');
    if (rec.media.some((m) => m.primary && m.kind !== 'harmonized')) err(where, 'seul un visuel harmonisé peut être primary');
    if (rec.preparation_status === 'ready') {
        if (!rec.media.some((m) => m.kind === 'original')) warn(where, 'fiche prête sans photo originale');
        if (!primaries.length) warn(where, 'fiche prête sans visuel harmonisé principal');
    }

    // Doublons internes (clé d'identité normalisée)
    const i = rec.identity;
    const key = [i.category, i.brand ?? i.producer ?? i.distillery, i.name, i.expression, i.age_years ?? i.age_statement, i.vintage, i.edition, i.batch, i.volume_ml, i.abv].map(norm).join('|');
    if (identityKeys.has(key)) warn(where, `identité identique à ${identityKeys.get(key)} (doublon probable)`);
    identityKeys.set(key, rec.record_id);
}

// Fiches non listées
for (const sub of ['records', 'notes']) {
    if (!existsSync(join(dir, sub))) continue;
    readdirSync(join(dir, sub))
        .filter((f) => f.endsWith('.json') && !listed.has(basename(f, '.json')))
        .forEach((f) => warn(`${sub}/${f}`, 'fiche présente mais absente du manifeste (ignorée)'));
}
if (hasPrivate && manifest.contains_private_data === false) err('manifest.json', 'contains_private_data = false alors que des fiches contiennent des données privées');

finish();

/** Dossier de notes : rattachement à une bouteille existante, jamais de création ni d'écrasement. */
function checkNotes(rec, entry, where) {
    if (!validateNotes(rec)) {
        schemaErrors(where, validateNotes);
        return;
    }
    if (rec.record_id !== entry.record_id) err(where, 'record_id différent de celui du manifeste');
    const minor = Number(rec.format_version.split('.')[1]);
    if (minor > SUPPORTED_MINOR) err(where, `version ${rec.format_version} plus récente que celles lues (1.0 à 1.${SUPPORTED_MINOR})`);
    hasPrivate = true;
    const t = rec.target;
    const key = t.catalogue_record_id ? `catalogue:${t.catalogue_record_id}` : `bouteille:${t.bottle_id}`;
    if (noteTargets.has(key)) err(where, `même bouteille visée que ${noteTargets.get(key)} : regrouper les notes dans une seule fiche`);
    noteTargets.set(key, rec.record_id);
    for (const [i, r] of (rec.private.ratings ?? []).entries()) {
        if (r.value_for_money != null && r.value_for_money_10 != null) err(where, `private.ratings[${i}] : ne donner qu'une seule des deux notes qualité-prix`);
        else if (r.value_for_money != null) warn(where, `private.ratings[${i}].value_for_money (1 à 5) est obsolète : préférer value_for_money_10`);
        const d = r.detail_20;
        if (d && r.score_100 != null && ['nez', 'bouche', 'finale', 'equilibre', 'plaisir'].every((k) => d[k] != null)) {
            const sum = d.nez + d.bouche + d.finale + d.equilibre + d.plaisir;
            if (Math.abs(sum - r.score_100) > 1) warn(where, `private.ratings[${i}] : détail (${sum}) ≠ note sur 100 (${r.score_100})`);
        }
    }
    const seen = new Set();
    (rec.private.ratings ?? []).forEach((r, i) => {
        const k = JSON.stringify([r.rated_on, r.score_100, r.comment ?? '']);
        if (seen.has(k)) warn(where, `private.ratings[${i}] : évaluation en double dans la fiche (sera ignorée)`);
        seen.add(k);
    });
}

function finish() {
    warnings.forEach((w) => console.log(`AVERTISSEMENT  ${w}`));
    errors.forEach((e) => console.log(`ERREUR         ${e}`));
    console.log(`\n${errors.length} erreur(s), ${warnings.length} avertissement(s) — ${errors.length ? 'dossier NON conforme' : 'dossier conforme au format ETIF v1'}`);
    process.exit(errors.length ? 1 : 0);
}
