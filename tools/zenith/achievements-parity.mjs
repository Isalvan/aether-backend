// Genera tests/Fixtures/zenith/achievements-parity.json: historiales sintéticos y lo que calcula la app
// (computeAchievements y tree de zenith-fit/src/stat-logic.ts) para comprobar que AchievementEngine coincide.
//
// Uso: empaquetar la lógica de la app con esbuild y pasar el paquete:
//   npx esbuild ../zenith-fit/src/stat-logic.ts --bundle --format=esm --platform=node --outfile=/tmp/stat-logic.mjs
//   node tools/zenith/achievements-parity.mjs /tmp/stat-logic.mjs > tests/Fixtures/zenith/achievements-parity.json
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

// La app calcula «hoy» con la hora del sistema: se fija para que el resultado sea estable.
const NOW = Date.parse('2026-11-30T10:00:00.000Z');
const RealDate = Date;
globalThis.Date = class extends RealDate {
  constructor(...args) { super(...(args.length ? args : [NOW])); }
  static now() { return NOW; }
};
const TODAY = '2026-11-30';

const { computeAchievements, tree } = await import(pathToFileURL(resolve(process.argv[2])).href);

// Generador determinista (mulberry32)
const rng = (seed) => () => {
  seed |= 0; seed = (seed + 0x6D2B79F5) | 0;
  let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
  t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
};
const DAY = 86400000;
const pad = (n) => String(n).padStart(2, '0');
const dateOf = (ms) => new RealDate(ms).toISOString().slice(0, 10);

const EXERCISES = [
  { id: 'bench-press', name: 'Press de banca', base: 60 },
  { id: 'squat', name: 'Sentadilla', base: 80 },
  { id: 'deadlift', name: 'Peso muerto', base: 100 },
  { id: 'overhead-press', name: 'Press militar', base: 40 },
  { id: 'barbell-row', name: 'Remo con barra', base: 55 },
  { id: 'pull-ups', name: 'Dominadas', base: 0 },
  { id: 'dips', name: 'Fondos', base: 0 },
  { id: 'c1', name: 'Press de banca inclinado', base: 50 },
  { id: 'c2', name: '  peso   muerto  rumano ', base: 90 },
  { id: 'c3', name: 'Sentadilla búlgara', base: 20 },
  { id: 'c4', name: 'Dominadas lastradas', base: 10 },
  { id: 'c5', name: 'Fondos en paralelas', base: 15 },
  { id: 'c6', name: 'PRESS MILITAR', base: 35 },
  { id: 'c7', name: 'Curl de bíceps', base: 12 },
  { id: 'c8', name: 'Prensa', base: 150 },
];
const MODES = ['Cinta', 'Correr', 'Ciclismo', 'Bici estática', 'Remo', 'Elíptica', 'Caminar', 'Otro'];

function strength(r, id, date, progress, routines) {
  const moves = [];
  const count = 1 + Math.floor(r() * 4);
  for (let e = 0; e < count; e++) {
    const ex = EXERCISES[Math.floor(r() * EXERCISES.length)];
    const sets = [];
    for (let s = 0, n = 1 + Math.floor(r() * 4); s < n; s++) {
      const roll = r();
      const kg = ex.base === 0 ? (r() < 0.6 ? 0 : Math.round(r() * 30 * progress)) : Math.round(ex.base * progress * (0.6 + r() * 0.6) * 2) / 2;
      const set = { id: `${id}-${e}-${s}`, type: roll < 0.12 ? 'W' : roll < 0.25 ? 'F' : 'R', kg, reps: 1 + Math.floor(r() * 20) };
      if (r() < 0.06) delete set.reps;
      if (r() < 0.4) set.rpe = 6 + Math.floor(r() * 9) / 2;
      if (set.type !== 'W' && r() < 0.1) set.drops = Array.from({ length: 1 + Math.floor(r() * 3) }, (_, d) => ({ kg: Math.max(0, kg - (d + 1) * 5), reps: 4 + Math.floor(r() * 6) }));
      sets.push(set);
    }
    moves.push({ exercise: { id: ex.id, name: ex.name, muscle: 'Pecho', equipment: 'Barra' }, sets });
  }
  const startMin = Math.floor(r() * 24 * 60);
  const dur = 20 + Math.floor(r() * 100);
  const end = (startMin + dur) % 1440;
  const w = { id, name: 'Fuerza', date, created: date, start: `${pad(Math.floor(startMin / 60))}:${pad(startMin % 60)}`, end: `${pad(Math.floor(end / 60))}:${pad(end % 60)}`, notes: '', moves };
  if (r() < 0.6) w.routineId = routines[Math.floor(r() * routines.length)];
  if (r() < 0.05) w.start = '';
  return w;
}

function cardio(r, id, date) {
  const startMin = Math.floor(r() * 24 * 60);
  const c = { mode: MODES[Math.floor(r() * MODES.length)], minutes: 5 + Math.floor(r() * 90) };
  if (r() < 0.7) c.km = Math.round(r() * 120) / 10;
  if (r() < 0.6) c.kcal = Math.floor(r() * 600);
  if (r() < 0.6) c.bpm = 90 + Math.floor(r() * 80);
  if (r() < 0.5) c.steps = Math.floor(r() * 15000);
  return { id, name: 'Cardio', date, created: date, start: `${pad(Math.floor(startMin / 60))}:${pad(startMin % 60)}`, end: '', notes: '', moves: [], cardio: c };
}

function history(seed, size) {
  const r = rng(seed);
  const routines = ['r1', 'r2', 'r3'];
  const start = RealDate.parse(TODAY) - size * 2 * DAY;
  const workouts = [];
  for (let i = 0; i < size; i++) {
    const date = dateOf(start + Math.floor(r() * size * 2.1) * DAY);
    workouts.push(r() < 0.25 ? cardio(r, `w${i}`, date) : strength(r, `w${i}`, date, 0.6 + (i / size) * 0.9, routines));
  }
  const weights = [];
  for (let d = 0; d < size; d++) if (r() < 0.7) weights.push({ id: `p${d}`, kg: 70 + Math.round(r() * 200) / 10, date: dateOf(start + d * 2 * DAY) });
  const protections = [];
  for (let d = 0; d < size / 6; d++) protections.push({ id: `s${d}`, date: dateOf(start + Math.floor(r() * size * 2.2) * DAY), reason: 'Enfermedad' });
  const weeksCount = 1 + Math.floor(r() * 3);
  const weeks = Array.from({ length: weeksCount }, () => ({
    days: Array.from({ length: 7 }, () => (r() < 0.45 ? routines[Math.floor(r() * 3)] : null)),
    deload: r() < 0.3,
  }));
  const plan = { id: 'plan', weeks, start: dateOf(start - Math.floor(r() * 20) * DAY), ...(r() < 0.2 ? { manual: Math.floor(r() * weeksCount) } : {}) };
  const days = r() < 0.5 ? [0, 2, 4].slice(0, 1 + Math.floor(r() * 3)) : [];
  const weekly = days.length ? undefined : 2 + Math.floor(r() * 4);
  return { workouts, weights, protections, plan, profile: { days, weekly } };
}

const cases = {
  vacio: { workouts: [], weights: [], protections: [], plan: { id: 'plan', weeks: [{ days: Array(7).fill(null), deload: false }], start: '2026-11-02' }, profile: { days: [] } },
};
[[1, 8], [2, 30], [3, 60], [4, 120], [5, 200], [6, 15], [7, 90]].forEach(([seed, size]) => { cases[`historial ${seed} (${size})`] = history(seed, size); });

const out = {};
for (const [name, h] of Object.entries(cases)) {
  const data = { ...h, routines: [], custom: [], templates: [] };
  const goal = h.profile.days.length || h.profile.weekly || 4;
  const list = computeAchievements(data);
  out[name] = {
    input: {
      workouts: h.workouts.map((w) => ({ id: w.id, date: w.date, start: w.start, end: w.end, routineId: w.routineId ?? null,
        cardio: w.cardio ? { minutes: w.cardio.minutes, km: w.cardio.km ?? null, kcal: w.cardio.kcal ?? null, bpm: w.cardio.bpm ?? null, steps: w.cardio.steps ?? null } : null,
        moves: w.moves.map((m) => ({ exercise: { id: m.exercise.id, name: m.exercise.name },
          sets: m.sets.map((s) => ({ type: s.type, kg: s.kg ?? null, reps: s.reps ?? null, rpe: s.rpe ?? null, drops: (s.drops || []).map((d) => ({ kg: d.kg ?? null, reps: d.reps ?? null, rpe: null })) })) })) })),
      weights: h.weights.map((w) => ({ date: w.date, kg: w.kg })),
      protections: h.protections.map((p) => ({ date: p.date })),
      plan: { weeks: h.plan.weeks, start: h.plan.start, manual: h.plan.manual ?? null },
      goal,
      today: TODAY,
    },
    expected: {
      list: list.map((a) => ({ id: a.id, level: a.level, ratio: Math.round(a.progress * 10000) / 10000, progressLabel: a.current, tiers: a.tiers })),
      tree: tree(data).map((n) => ({ id: n.id, unlocked: n.done, met: n.reqs.map((q) => q.ok) })),
    },
  };
}
process.stdout.write(JSON.stringify(out) + '\n');
