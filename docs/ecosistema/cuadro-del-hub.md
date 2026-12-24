# El cuadro de cada app en el Hub

El Hub pinta un cuadro por aplicación. **Cada aplicación decide qué enseña en el suyo** y el Hub solo lo pinta: añadir una app o cambiar lo que cuenta no obliga a tocar el Hub.

## Cómo se encuentra

`GET /api/v1/applications` devuelve `hub_card_url` en cada aplicación a la que tiene acceso la cuenta:

- Las apps que viven en este backend lo tienen solas: basta con que exista una ruta llamada `hub-card.<clave>` (por ejemplo `hub-card.flowt`). Sale como ruta relativa a la API.
- Las demás lo indican en su ficha del catálogo, en `public_config.hub_card_url`, con la URL completa. Tiene prioridad sobre la ruta.
- Con `null`, el Hub pinta su nombre, su logo y su color del catálogo, con el botón de entrar.

El navegador pide cada cuadro por separado con la cookie de sesión de Aether. Si uno falla o tarda más de 8 segundos, ese cuadro se queda como el de una app sin `hub_card_url` y los demás siguen igual. Una app en otro subdominio tiene que permitir CORS con credenciales al origen del Hub, y solo a ese. Quien no tiene acceso a la app recibe un 403 y no ve el cuadro.

## Qué responde

Todo es opcional menos `version`. Las URL relativas se resuelven contra la del propio cuadro, salvo `action.path`, que se resuelve contra la `frontend_url` del catálogo. El Hub ignora los campos que no conoce.

```json
{
  "data": {
    "version": 1,
    "look": {
      "background": ["#ff895b", "#f2512f"],
      "ink": "#2a0f06",
      "button": "#2a0f06",
      "button_ink": "#ffffff",
      "title_font": "condensed",
      "size": "wide",
      "art": "/hub/zenith.svg"
    },
    "label": "Hoy toca",
    "title": "Torso A",
    "title_private": false,
    "detail": "6 ejercicios, 20 series",
    "notes": [{ "text": "Mañana, Spotify: 11,99 €", "private": true }],
    "days": [{ "label": "L", "name": "Lunes", "state": "done", "today": false }],
    "images": [{ "url": "/api/v1/images/…/cutout?v=2", "alt": "Camisa azul", "cutout": true }],
    "action": { "label": "Empezar", "path": "/#home" }
  }
}
```

| Campo | Qué es |
| --- | --- |
| `look.background` | Uno o dos colores `#rrggbb`. Con dos, degradado. |
| `look.floor` | Color de una franja de suelo en la parte de abajo. |
| `look.ink`, `look.button`, `look.button_ink` | Colores del texto y del botón. Contraste mínimo de 4,5. |
| `look.title_font` | `plain` (por defecto), `condensed` o `pixel`. |
| `look.size` | Tamaño preferido: `wide` (dos columnas), `tall` (dos filas) o `normal`. El Hub lo ajusta para no dejar huecos. |
| `look.art` | Logo o dibujo sin fondo (SVG, PNG o WebP). |
| `label`, `title`, `detail` | Textos ya redactados en español, listos para enseñar. |
| `title_private`, `notes[].private` | Se tapan cuando se ocultan los importes en el Hub. |
| `notes` | Hasta 3 líneas. |
| `days` | Los siete días de la semana, de lunes a domingo. `state`: `done`, `planned` o `rest`. |
| `images` | Hasta 4, en el orden en que se enseñan. `cutout` indica que no tiene fondo. |
| `action` | Un botón. `label` y `path` dentro de la app. |

El cuadro es solo de lectura y no incluye identificadores internos.

## Qué enseña cada una

| App | Situación | Cuadro |
| --- | --- | --- |
| Zenith | Entreno a medias | «Entreno a medias», su nombre y «Seguir». |
| Zenith | Queda una rutina de esta semana sin hacer, de un día anterior | «Pendiente del lunes» (el día más antiguo), la rutina, ejercicios y series, y «Empezar». |
| Zenith | Solo falta la rutina de hoy | «Hoy toca», la rutina, ejercicios y series, y «Empezar». |
| Zenith | Hay rutinas, pero ninguna en el plan | «Última rutina», la última de la lista, ejercicios y series, y «Empezar». |
| Zenith | Ya ha entrenado hoy | «Hecho», el nombre del último entreno de hoy y «Ver». |
| Zenith | No hay nada que proponer | «Hoy», «Descanso» y «Abrir». |
| Flowt | Siempre | «Gastado en» el mes y el importe en la divisa base, neto como en Flowt. |
| Flowt | Hay correos del banco por revisar | Botón «Revisar N correos», que lleva a los correos. Si no, «Abrir». |
| Flowt | Un cobro en los próximos 7 días | El más próximo, con su día y su importe. |
| Percha | Hay prendas marcadas para hoy | «Hoy llevas», sus nombres y sus fotos, de arriba abajo, y «Cambiar». |
| Percha | No hay ninguna | «¿Qué te pones hoy?» y «Elegir». |
| Radar | Hay algo que comprar hoy | «Para comprar hoy», el producto, su precio y hasta 3 más. |
| Radar | No hay nada | «Nada que comprar hoy» y cuántos productos vigila. |
