#!/usr/bin/env node
// Exporta los datos de Flowt de un usuario desde Firestore a un fichero JSON para `php artisan flowt:import`.
//
// Solo lee: usa únicamente get() y nunca escribe, actualiza ni borra nada en Firebase.
// Lo ejecuta el propietario en su equipo, con su propia cuenta de servicio:
//
//   npm install firebase-admin
//   GOOGLE_APPLICATION_CREDENTIALS=/ruta/a/la/cuenta-de-servicio.json \
//     node export.mjs --uid <uid de Firebase> --out flowt-export.json
//
// El fichero resultante contiene datos financieros personales: no lo subas al repositorio ni lo compartas.

import { writeFileSync } from 'node:fs';
import { applicationDefault, initializeApp } from 'firebase-admin/app';
import { getFirestore, Timestamp } from 'firebase-admin/firestore';

const args = Object.fromEntries(
  process.argv.slice(2).reduce((pairs, value, index, all) => {
    if (value.startsWith('--')) pairs.push([value.slice(2), all[index + 1]]);
    return pairs;
  }, []),
);

if (!args.uid || !args.out) {
  console.error('Uso: node export.mjs --uid <uid de Firebase> --out <fichero.json>');
  process.exit(1);
}

initializeApp({ credential: applicationDefault() });
const db = getFirestore();

// Firestore devuelve fechas como Timestamp: se pasan a ISO 8601 en UTC. El resto se conserva tal cual.
function plain(value) {
  if (value instanceof Timestamp) return value.toDate().toISOString();
  if (value instanceof Date) return value.toISOString();
  if (Array.isArray(value)) return value.map(plain);
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).map(([key, inner]) => [key, plain(inner)]));
  }
  return value;
}

const documents = (snapshot) => snapshot.docs.map((doc) => ({ id: doc.id, ...plain(doc.data()) }));
const owned = async (name) => documents(await db.collection(name).where('id_propietario', '==', args.uid).get());
const nested = async (name) => documents(await db.collection(name).doc(args.uid).collection('items').get());

const settings = await db.collection('settings').doc(args.uid).get();
const reviewConfiguration = await db.collection('review_configuration').doc(args.uid).get();

const result = {
  format: 'flowt-firestore-export',
  version: 1,
  exported_at: new Date().toISOString(),
  owner_uid: args.uid,
  collections: {
    huchas: await owned('huchas'),
    movimientos: await owned('movimientos'),
    suscripciones: await owned('suscripciones'),
    categorias: await nested('categorias'),
    bancos: await nested('bancos'),
    // El PIN no se exporta: el backend no lo importa y no debe viajar en el fichero.
    settings: settings.exists
      ? Object.fromEntries(Object.entries(plain(settings.data())).filter(([key]) => !/pin/i.test(key)))
      : {},
    // Reglas categoría → cartera de la revisión asistida.
    review_configuration: reviewConfiguration.exists ? plain(reviewConfiguration.data()) : {},
  },
};

writeFileSync(args.out, JSON.stringify(result, null, 2));
for (const [name, value] of Object.entries(result.collections)) {
  console.log(`${name}: ${Array.isArray(value) ? value.length : Object.keys(value).length}`);
}
console.log(`Exportación guardada en ${args.out}`);
