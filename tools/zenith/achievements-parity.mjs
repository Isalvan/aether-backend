// Genera tests/Fixtures/zenith/achievements-parity.json: historiales sintéticos y el resultado del motor de
// logros de la aplicación (zenith-fit/src/utils/achievements/engine.js) para comprobar que el port PHP coincide.
//
// Uso: empaquetar el motor de la app con esbuild y pasar el paquete:
//   npx esbuild ../zenith-fit/src/utils/achievements/engine.js --bundle --format=esm --platform=node --outfile=/tmp/engine.mjs
//   node tools/zenith/achievements-parity.mjs /tmp/engine.mjs > tests/Fixtures/zenith/achievements-parity.json
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

const { evaluateAchievements } = await import(pathToFileURL(resolve(process.argv[2])).href);

// Generador determinista (mulberry32)
const rng = (seed) => () => {
  seed |= 0; seed = (seed + 0x6D2B79F5) | 0;
  let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
  t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
};

const NOW = '2026-11-30T10:00:00.000Z';
const DAY = 86400000;
const pad = (n) => String(n).padStart(2, '0');

const EXERCISES = [
  { exerciseId: 'bench-press', name: 'PRESS DE BANCA', base: 60 },
  { exerciseId: 'squat', name: 'SENTADILLA', base: 80 },
  { exerciseId: 'deadlift', name: 'PESO MUERTO', base: 100 },
  { exerciseId: 'overhead-press', name: 'PRESS MILITAR', base: 40 },
  { exerciseId: 'barbell-row', name: 'REMO CON BARRA', base: 55 },
  { exerciseId: 'pull-ups', name: 'DOMINADAS', base: 0 },
  { exerciseId: 'dips', name: 'FONDOS', base: 0 },
  { exerciseId: 'custom-1', name: 'Press de banca inclinado', base: 50 },
  { exerciseId: 'custom-2', name: '  peso   muerto  rumano ', base: 90 },
  { exerciseId: 'custom-3', name: 'Sentadilla búlgara', base: 20 },
  { exerciseId: 'custom-4', name: 'Dominadas lastradas', base: 10 },
  { exerciseId: 'custom-5', name: 'Fondos en paralelas', base: 15 },
  { exerciseId: null, name: 'Press Militar con Barra', base: 35 },
  { exerciseId: null, name: 'Curl de bíceps', base: 12 },
  { exerciseId: '0193a1b2-0000-7000-8000-000000000001', name: 'Prensa', base: 150 },
];

function strengthWorkout(r, id, at, progress, lightning = false) {
  const count = lightning ? 4 : 2 + Math.floor(r() * 4);
  const exercises = [];
  for (let e = 0; e < count; e++) {
    const def = EXERCISES[Math.floor(r() * EXERCISES.length)];
    const sets = [];
    const setCount = lightning ? 4 : 1 + Math.floor(r() * 4);
    for (let s = 0; s < setCount; s++) {
      const roll = r();
      let weight = def.base === 0 ? (r() < 0.6 ? 0 : Math.round(r() * 40 * progress)) : Math.round((def.base * progress * (0.7 + r() * 0.5)) * 2) / 2;
      let reps = 1 + Math.floor(r() * 25);
      const set = { setType: roll < 0.12 ? 'W' : roll < 0.25 ? 'F' : 'R', weight, reps, rpe: r() < 0.1 ? 10 : r() < 0.5 ? 8 : '' };
      if (r() < 0.05) set.reps = '';
      if (r() < 0.05) set.weight = String(weight);
      if (r() < 0.04) set.reps = 0;
      if (r() < 0.12) {
        set.setKind = 'dropset';
        const drops = Math.floor(r() * 6);
        set.drops = Array.from({ length: drops }, (_, d) => ({ weight: r() < 0.1 ? '' : Math.max(0, weight - (d + 1) * 5), reps: r() < 0.1 ? 0 : 4 + Math.floor(r() * 8) }));
        if (r() < 0.3) set.setType = 'W';
      } else if (r() < 0.5) {
        set.setKind = 'normal';
        set.drops = [];
      }
      sets.push(set);
    }
    exercises.push({ exerciseId: def.exerciseId, name: def.name, sets });
  }
  return { id, sessionType: r() < 0.1 ? null : 'strength', date: at, exercises };
}

function cardioWorkout(r, id, at) {
  return {
    id, sessionType: 'cardio', date: at, exercises: [],
    cardioStats: {
      type: 'Correr', duration: Math.floor(r() * 160), distance: Math.round(r() * 4500) / 100,
      calories: Math.floor(r() * 1700), heartRate: r() < 0.3 ? 0 : 90 + Math.floor(r() * 80), steps: Math.floor(r() * 30000),
    },
  };
}

function scenario(seed, { days = 760, versions = true, pending = true, density = 0.55 } = {}) {
  const r = rng(seed);
  const start = Date.parse(`${NOW.slice(0, 10)}T00:00:00Z`) - days * DAY;
  const workouts = [];
  for (let d = 0; d <= days + 3; d++) {
    if (r() > density) continue;
    const sessions = r() < 0.08 ? 2 : 1;
    for (let k = 0; k < sessions; k++) {
      const hour = r() < 0.15 ? 5 + Math.floor(r() * 3) : r() < 0.2 ? 20 + Math.floor(r() * 4) : 9 + Math.floor(r() * 10);
      const minute = Math.floor(r() * 60);
      const instant = new Date(start + d * DAY + hour * 3600000 + minute * 60000);
      const id = `w${seed}-${pad(d)}-${k}`;
      const progress = 0.8 + (d / days) * 1.2;
      const kind = r();
      const lightning = kind > 0.93;
      const workout = kind < 0.22 ? cardioWorkout(r, id, instant.toISOString()) : kind < 0.24 ? { id, sessionType: 'yoga', date: instant.toISOString() } : strengthWorkout(r, id, instant.toISOString(), progress, lightning);
      const length = lightning ? 25 + Math.floor(r() * 30) : 20 + Math.floor(r() * 90);
      const end = new Date(instant.getTime() + length * 60000);
      if (r() < 0.9) workout.startTime = `${r() < 0.1 ? hour : pad(hour)}:${pad(minute)}`;
      if (r() < 0.85) workout.endTime = `${pad(end.getUTCHours())}:${pad(end.getUTCMinutes())}`;
      if (r() < 0.05) { workout.createdAt = workout.date; delete workout.date; }
      workouts.push(workout);
    }
  }
  const weightLogs = [];
  for (let d = 0; d <= days; d++) {
    if (r() < (d % 120 < 70 ? 0.95 : 0.3)) {
      const id = new Date(start + d * DAY).toISOString().slice(0, 10);
      weightLogs.push(r() < 0.5 ? { id, date: id, weight: 78 + Math.round(r() * 80) / 10 } : { id, weight: String(78 + Math.round(r() * 80) / 10) });
    }
  }
  const protections = [];
  for (let d = 0; d <= days + 20; d++) {
    if (r() < 0.04) {
      const id = new Date(start + d * DAY).toISOString().slice(0, 10);
      protections.push(r() < 0.5 ? { id, date: id, reason: 'sick' } : { id, reason: 'vacation' });
    }
  }
  const routine = (n) => `routine-${n}`;
  const week = (days, deload = false) => {
    const w = { 0: null, 1: null, 2: null, 3: null, 4: null, 5: null, 6: null };
    days.forEach((d, i) => { w[d] = routine(i); });
    if (deload) w.deload = true;
    return w;
  };
  const planVersions = versions ? [
    { id: '1970-01-05', weeksCount: 1, startDate: '2024-01-01', manualActiveWeek: null, weeks: { 0: week([1, 3, 5]) } },
    { id: '2025-03-03', weeksCount: 3, startDate: '2025-03-03', manualActiveWeek: null, weeks: { 0: week([1, 2, 4, 5]), 1: week([1, 3, 5]), 2: week([1, 2, 3, 4], true) } },
    { id: '2025-09-01', weeksCount: 2, startDate: '2025-08-20', manualActiveWeek: 1, weeks: { 0: week([1, 4]), 1: week([2, 4, 6], true) } },
    { id: '2026-02-02', weeksCount: 4, startDate: '2026-01-14', manualActiveWeek: null, weeks: { 0: week([1, 3, 5, 6]), 1: week([1, 2, 3]), 2: week([0, 2, 4]), 3: week([1, 5], true) } },
    { id: 'no-es-fecha', weeksCount: 1, weeks: { 0: week([0, 1, 2, 3, 4, 5, 6]) } },
  ] : [];
  const weeklyPlan = {
    weeksCount: 2, startDate: versions ? '2026-01-14' : '2025-06-04', manualActiveWeek: null,
    weeks: { 0: week([1, 3, 5]), 1: week([2, 4], true) },
    ...(pending ? { pendingPlan: { effectiveFrom: '2026-05-04', plan: { weeksCount: 1, startDate: '2026-05-04', manualActiveWeek: null, weeks: { 0: week([1, 2, 4, 6]) } } } } : {}),
  };
  return { workouts, weightLogs, protections, weeklyPlan, planVersions, now: NOW };
}

const scenarios = {
  vacio: { workouts: [], weightLogs: [], protections: [], weeklyPlan: null, planVersions: [], now: NOW },
  sin_plan: { ...scenario(7, { days: 150, density: 0.5 }), weeklyPlan: null, planVersions: [] },
  versiones: scenario(11, { days: 700, density: 0.3 }),
  plan_actual_con_pendiente: scenario(23, { versions: false, days: 400, density: 0.4 }),
  plan_actual_sin_pendiente: scenario(29, { versions: false, pending: false, days: 300, density: 0.7 }),
  denso: scenario(41, { days: 260, density: 0.9 }),
  ligero: scenario(53, { days: 400, density: 0.2 }),
};

const out = {};
for (const [name, input] of Object.entries(scenarios)) {
  const result = evaluateAchievements(input);
  out[name] = { input, expected: { list: result.list, tree: result.tree, summary: result.summary } };
}
process.stdout.write(`${JSON.stringify(out)}\n`);
