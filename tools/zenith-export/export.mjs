/**
 * Uso (con firebase-admin ya disponible en el entorno Node del propietario):
 * GOOGLE_APPLICATION_CREDENTIALS=/ruta/credenciales.json node tools/zenith-export/export.mjs --uid UID --out export.json
 * Solo lectura: no modifica Firebase. El fichero contiene datos personales; custodiarlo y no subirlo al repositorio.
 */
import { applicationDefault, initializeApp } from 'firebase-admin/app';
import { getFirestore, Timestamp } from 'firebase-admin/firestore';
import { writeFile } from 'node:fs/promises';
import { parseArgs } from 'node:util';

const forbidden = new Set(['mcpKey', 'mcpCreatedAt', 'mcpRevokedAt']);

function serialize(value) {
  if (value instanceof Timestamp) return value.toDate().toISOString();
  if (value instanceof Date) return value.toISOString();
  if (Array.isArray(value)) return value.map(serialize);
  if (value !== null && typeof value === 'object') {
    if (Object.getPrototypeOf(value) !== Object.prototype && Object.getPrototypeOf(value) !== null) {
      throw new Error('Tipo de campo no admitido en el contrato de exportación.');
    }
    return Object.fromEntries(Object.entries(value)
      .filter(([key]) => !forbidden.has(key))
      .map(([key, entry]) => [key, serialize(entry)]));
  }
  return value;
}

async function main() {
  const { values } = parseArgs({ options: { uid: { type: 'string' }, out: { type: 'string' } } });
  if (!values.uid?.trim() || values.uid.includes('/') || !values.out?.trim() || !process.env.GOOGLE_APPLICATION_CREDENTIALS) {
    throw new Error('Son obligatorios --uid, --out y GOOGLE_APPLICATION_CREDENTIALS.');
  }
  initializeApp({ credential: applicationDefault() });
  const db = getFirestore();
  const uid = values.uid;
  const single = async (path) => {
    const document = await db.doc(path).get();
    return document.exists ? { ...serialize(document.data()), id: document.id } : null;
  };
  const owned = async (collection) => {
    const result = await db.collection(collection).where('userId', '==', uid).get();
    return result.docs.map(document => ({ ...serialize(document.data()), id: document.id }));
  };
  const entries = async (path) => {
    const result = await db.collection(path).get();
    return result.docs.map(document => ({ ...serialize(document.data()), id: document.id }));
  };
  const [settings, exercises, routines, plan, templates, workouts, weights, protections, penalties, planVersions, achievementsSeen, pushDevices] = await Promise.all([
    single(`user_settings/${uid}`), owned('custom_exercises'), owned('routines'), single(`weekly_plans/${uid}`),
    owned('weekly_templates'), owned('workouts'), entries(`weight_logs/${uid}/entries`), entries(`streak_protections/${uid}/entries`),
    // Espejo de las multas del worker antiguo; lo importa automation:penalties:import-history.
    entries(`penalty_status/${uid}/days`),
    // Historial del plan semanal (un documento por lunes de entrada en vigor); lo usan los logros de constancia.
    entries(`weekly_plans/${uid}/versions`),
    // Niveles de logros ya celebrados, para no repetir celebraciones tras migrar.
    single(`users/${uid}/stats/achievements`),
    // Dispositivos con notificaciones: con las mismas claves VAPID siguen funcionando sin volver a suscribirse.
    entries(`push_subscriptions/${uid}/devices`),
  ]);
  const data = { format: 'zenith-firestore-export', version: 1, exported_at: new Date().toISOString(), owner_uid: uid,
    collections: { user_settings: settings, custom_exercises: exercises, routines, weekly_plan: plan,
      weekly_templates: templates, workouts, weight_entries: weights, streak_protections: protections, penalty_days: penalties,
      weekly_plan_versions: planVersions, achievements_seen: achievementsSeen, push_devices: pushDevices } };
  // Exclusive creation prevents accidentally replacing an earlier export; restrictive permissions on POSIX.
  await writeFile(values.out, `${JSON.stringify(data, null, 2)}\n`, { flag: 'wx', mode: 0o600 });
  console.log('Exportación completada. El fichero contiene datos personales.');
}

main().catch(() => {
  console.error('No se ha podido exportar. Comprueba argumentos, credenciales, permisos y que el destino no exista.');
  process.exitCode = 1;
});
