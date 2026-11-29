# Guía de importación de Flowt

Guía de uso paso a paso para importar datos de Flowt desde una exportación JSON de Firestore en `aether-backend`.

## Principios y modelo de operación

- **Sin acceso directo a Firebase**: El importador nunca se conecta a Firebase ni realiza peticiones de red. Procesa exclusivamente un fichero JSON generado previamente en local por el propietario mediante el script de utilidad `tools/flowt-export/export.mjs`.
- **Convivencia y repetibilidad**: La aplicación actual de Flowt sobre Firebase sigue activa y no se apaga. Firebase permanece en modo de solo lectura para este proyecto. La importación es repetible e idempotente: puede ejecutarse tantas veces como sea necesario a medida que se produzcan datos nuevos en Firebase, sin corte de servicio hasta que el propietario lo decida de forma explícita.
- **Protección de datos financieros personales**: El fichero exportado contiene conceptos, importes y cuentas de carácter financiero personal. Dicho fichero está excluido del control de versiones mediante `.gitignore` (`flowt-export.json`) y nunca debe subirse al repositorio Git ni compartirse.
- **Copia de seguridad obligatoria**: Antes de ejecutar una importación real en un entorno de producción o con datos persistentes, es preceptivo contar con una copia de seguridad reciente y verificada de la base de datos relacional de Aether.
- **Reconstrucción contable de saldos**: El saldo de las carteras en origen no se importa como un valor estático en la tabla de carteras. En `aether-backend`, los saldos se reconstruyen dinámicamente sumando los asientos de los movimientos contabilizados (`status = 'posted'`). La conciliación compara el saldo reconstruido frente al saldo declarado en origen (`saldo_acumulado`). Una deuda ausente en origen se interpreta como cero (`deuda_pendiente || 0`), idéntico al comportamiento de la aplicación de origen; sin embargo, un saldo ausente en origen se muestra como no determinable y nunca se supone cero.
- **Estado de verificación**: El importador ha sido verificado exhaustivamente mediante pruebas automatizadas con datos sintéticos (`tests/Feature/Flowt/ImportFlowtTest.php`). La importación de datos reales no se ha realizado y constituye una decisión que corresponde al propietario. Asimismo, el script de exportación no se ha podido probar contra Firebase en este entorno.

---

## 1. Requisitos previos

1. Contenedores de Docker de `aether-backend` en ejecución (`app`, `postgres`, etc.).
2. Una cuenta de usuario en Aether previamente registrada y activa (`status = 'active'`).
3. La aplicación `flowt` debe estar disponible en el catálogo de aplicaciones y activada para dicha cuenta de usuario (`user_applications.activated_at` no nulo).
4. Migraciones de persistencia aplicadas en PostgreSQL, incluyendo la migración `2026_10_13_140000_create_flowt_import_tables.php` que crea las tablas `flowt_financial_accounts`, `migration_runs`, `migration_id_mappings` y las columnas asociadas en `flowt_transactions`.
5. El archivo JSON exportado accesible desde el contenedor `app` (por ejemplo, en `storage/app/` o en una ruta compartida por volumen).

---

## 2. Generación de la exportación desde Firestore

La exportación la ejecuta el propietario en su equipo personal con Node.js, utilizando su propia cuenta de servicio de Firebase:

```bash
npm install firebase-admin
GOOGLE_APPLICATION_CREDENTIALS=/ruta/a/la/cuenta-de-servicio.json \
  node tools/flowt-export/export.mjs --uid <uid de Firebase> --out flowt-export.json
```

### Comportamiento del script `tools/flowt-export/export.mjs`

- **Solo lectura**: Emplea únicamente consultas `get()` de Firestore. Nunca escribe, modifica ni elimina documentos en Firebase.
- **Opciones de línea de comandos**: Admite exclusivamente dos parámetros:
  - `--uid <uid de Firebase>`: Identificador del propietario cuyos datos se desean exportar.
  - `--out <fichero.json>`: Ruta de destino donde se guardará el fichero JSON.
- **Normalización de tipos**: Las fechas almacenadas en Firestore como objetos `Timestamp` o `Date` se convierten a cadenas de texto ISO 8601 en UTC (`YYYY-MM-DDTHH:mm:ss.sssZ`). Los demás tipos primitivos se preservan tal cual.
- **Exclusión estricta del PIN**: Por diseño de seguridad, los campos que coincidan con la expresión regular `/pin/i` en la colección `settings` se descartan antes de escribir el archivo. El PIN no se exporta ni viaja en el fichero JSON.
- **Colecciones exportadas**:
  - `huchas`: Documentos de la colección raíz `huchas` filtrados por `id_propietario == uid`.
  - `movimientos`: Documentos de la colección raíz `movimientos` filtrados por `id_propietario == uid`.
  - `suscripciones`: Documentos de la colección raíz `suscripciones` filtrados por `id_propietario == uid`.
  - `categorias`: Documentos de la subcolección `categorias/{uid}/items`.
  - `bancos`: Documentos de la subcolección `bancos/{uid}/items`.
  - `settings`: Documento `settings/{uid}`, sin campos de PIN.

---

## 3. Formato del fichero JSON

El fichero de exportación generado presenta la estructura validada por `ExportReader`:

```json
{
  "format": "flowt-firestore-export",
  "version": 1,
  "exported_at": "2026-10-13T17:00:00.000Z",
  "owner_uid": "uid-del-propietario",
  "collections": {
    "huchas": [
      { "id": "hucha_1", "nombre": "Principal", "es_principal": true, ... }
    ],
    "movimientos": [
      { "id": "mov_1", "tipo": "gasto", "importe": 42.50, ... }
    ],
    "suscripciones": [
      { "id": "sub_1", "nombre": "Servicio", "importe": 9.99, ... }
    ],
    "categorias": [
      { "id": "custom_012345...", "label": "Gimnasio", "tipo": "gasto" }
    ],
    "bancos": [
      { "id": "banco_1", "nombre": "Mi Banco" }
    ],
    "settings": {
      "divisa": "EUR",
      "inicio_periodo": "nomina",
      "horas_semanales": 40,
      "umbral_compra_pequena": 15.00,
      "cifra_destacada": "balance"
    }
  }
}
```

### Reglas de validación del formato
- Cabecera: `format` debe ser `'flowt-firestore-export'`, `version` debe ser `1`, `owner_uid` debe ser una cadena no vacía y `exported_at` debe ser una fecha ISO 8601 en UTC válida.
- Listas de documentos: Las colecciones `huchas`, `movimientos`, `suscripciones`, `categorias` y `bancos` deben ser arrays (listas) de objetos JSON.
- Identificadores de documento: Cada documento dentro de una lista debe incluir una propiedad `id` de tipo cadena, no vacía, con longitud máxima de 512 caracteres y sin duplicados dentro de la misma colección.
- Ajustes: La propiedad `collections.settings` debe ser un objeto JSON.

---

### Revisión asistida, Renta y avisos descartados

Tras los movimientos, el importador copia lo que la app Flowt guarda dentro de cada uno:

| Firestore | Backend |
| --- | --- |
| `es_interno` | `is_internal` |
| `categoria_sugerida`, `categoria_confianza` | `suggested_category_id`, `suggested_category_confidence` (`baja` si falta) |
| `renta` (`no` incluido), `renta_sugerida`, `renta_revisada` | `tax_kind` (`none`), `suggested_tax_kind`, `tax_reviewed_at` (fecha de la exportación) |
| `review_version`, `review_protected_fields`, `field_provenance` | Los mismos campos con nombres del backend (`concepto` → `concept`, `categoria` → `category_id`, `suscripcion_id` → `subscription_id`, `hucha_id` → `wallet_id`) |
| `duplicados_descartados`, `compensaciones_descartadas` | `flowt_transaction_dismissals` (duplicados en las dos direcciones) |
| `review_configuration.category_huchas` | Reglas categoría → cartera de la revisión |

En un traspaso manda el documento del gasto. Estos datos solo se vuelven a aplicar cuando cambian en origen, así que una decisión tomada ya en el backend no se pisa al repetir la misma exportación. Los descartes solo se añaden. El historial, las preguntas y los trabajos de la revisión del Worker no se importan: la procedencia conserva si el campo lo decidió el usuario o la revisión automática, con `source_detail` `flowt_import`, pero no qué revisión fue, de modo que una revisión anterior a la migración no se puede revertir desde el backend. `review_configuration` es opcional en el fichero; si está, debe ser un objeto.

## 4. Ejecución del comando `flowt:import`

El comando se invoca mediante Artisan dentro del contenedor `app` de Docker:

```bash
docker compose exec app php artisan flowt:import <fichero> --user=<correo> [opciones]
```

En entornos de producción basados en `compose.prod.yml`:

```bash
docker compose -f compose.prod.yml --env-file .env.production exec app php artisan flowt:import <fichero> --user=<correo> [opciones]
```

### Parámetros y opciones

- `<fichero>` (argumento posicional obligatorio): Ruta al archivo JSON dentro del contenedor.
- `--user=<correo>` (opción obligatoria): Correo electrónico de la cuenta de usuario de Aether destinataria de la importación. La cuenta debe existir, estar activa y tener Flowt habilitado.
- `--dry-run`: Modo simulación. Ejecuta toda la importación, calcula conciliaciones e imprime el informe dentro de una transacción de base de datos que al finalizar revierte todos los cambios (`rollback`). Ningún dato se guarda en PostgreSQL.
- `--prune`: Depuración de entidades desaparecidas. Si una entidad importada previamente ya no aparece en el fichero JSON actual, el comando procede a desactivarla o anularla en destino (ver sección sobre repetición). Sin esta opción, las entidades desaparecidas se reportan como incidencias pero se conservan sin alterar.
- `--adjust`: Ajuste automático de diferencias de conciliación. Si una cartera presenta diferencias entre el saldo acumulado declarado en origen y el saldo contable reconstruido desde los movimientos, y el saldo de origen es determinable, genera una transacción de ajuste (`kind: 'adjustment'`, concepto `'Ajuste de conciliación de la importación'`) por la diferencia exacta para cuadrar ambos saldos.
- `--report=<ruta>`: Guarda el informe detallado en un fichero JSON en la ruta especificada. La ruta debe ser escribible y no puede coincidir con el fichero de entrada. La escritura del informe se realiza justo antes de confirmar la transacción de base de datos; si falla la escritura en disco, la importación se cancela y se revierte por completo.

### Códigos de salida

- **`0`**: Éxito sin diferencias. La importación o simulación ha concluido satisfactoriamente y no existen diferencias de saldo ni de deuda en ninguna cartera (`hasDifferences() === false`).
- **`1`**: Error en la ejecución. Ocurre si faltan opciones obligatorias (`--user`), la cuenta no existe o no está activa, faltan tablas o modelos en la base de datos, el archivo no existe o contiene JSON inválido, la ruta del informe no es escribible, o se produce cualquier error interno durante la transacción. No se confirma ningún cambio en la base de datos.
- **`2`**: Finalización con diferencias de conciliación (`hasDifferences() === true`). La importación o simulación ha terminado y se ha procesado, pero existen carteras con discrepancias no corregidas entre el saldo o deuda de origen y los valores reconstruidos.
  También se devuelve `2` cuando algún movimiento del propietario no se ha podido importar (por ejemplo, fecha inválida o hucha inexistente), aunque los saldos cuadren o se haya usado `--adjust`: sin ese movimiento el historial está incompleto y el ajuste solo lo estaría tapando.

---

## 5. Orden recomendado de operaciones

Para realizar una importación limpia y segura, siga este orden:

1. **Copia de seguridad**: Ejecutar un volcado de PostgreSQL mediante el servicio de copias de seguridad de Aether (`docker compose ... run --rm backup /usr/local/bin/backup.sh`) antes de aplicar cambios reales.
2. **Simulación previa (`--dry-run`)**:
   ```bash
   docker compose exec app php artisan flowt:import /ruta/flowt-export.json --user=propietario@ejemplo.com --dry-run --report=/ruta/informe-simulacion.json
   ```
3. **Lectura y análisis del informe**: Revisar la salida en pantalla y el archivo JSON generado. Comprobar recuentos, incidencias reportadas y la tabla de conciliación por cartera. Si el código de salida es `2`, evaluar si las diferencias corresponden a movimientos no contabilizados en origen o desfases históricos.
4. **Importación real**:
   Ejecutar sin `--dry-run`:
   ```bash
   docker compose exec app php artisan flowt:import /ruta/flowt-export.json --user=propietario@ejemplo.com --report=/ruta/informe-real.json
   ```
   Si se desea cuadrar automáticamente los saldos con transacciones de ajuste, añadir la opción `--adjust`. Si se desea sincronizar eliminaciones de entidades respecto al origen, añadir `--prune`.
5. **Repetición periódica**: A medida que el propietario continúe utilizando la aplicación sobre Firebase, pueden generarse nuevas exportaciones y ejecutarse nuevamente el comando sobre la misma cuenta sin riesgo de duplicar datos.

---

## 6. Cómo leer el informe

Al finalizar la ejecución, el comando presenta en consola varias secciones:

### 1. Tabla de recuentos por colección

Muestra una fila por cada colección procesada con las siguientes columnas literales:

| Colección | Leídos | Creados | Actualizados | Sin cambios | Omitidos | Anulados y recreados | Depurados |
| --- | --- | --- | --- | --- | --- | --- | --- |

- **Leídos** (`read`): Total de documentos encontrados en el array de la colección en el archivo JSON.
- **Creados** (`created`): Nuevas filas insertadas en la base de datos de Aether.
- **Actualizados** (`updated`): Filas preexistentes cuyos metadatos descriptivos han sido modificados.
- **Sin cambios** (`unchanged`): Entidades que ya existían con idéntico contenido (mismo hash SHA-256 normalizado) y que no requirieron escritura en disco.
- **Omitidos** (`skipped`): Documentos del JSON descartados por datos inválidos o incompletos.
- **Anulados y recreados** (`reposted`): Movimientos contables cuyo contenido financiero cambió respecto a una importación previa; la transacción anterior pasa a estado anulado (`voided`) y se registra una nueva transacción contabilizada (`posted`).
- **Depurados** (`pruned`): Filas asociadas a documentos desaparecidos en la exportación que han sido archivadas, borradas lógicamente o anuladas al utilizar la opción `--prune`.

### 2. Omitidos por motivo

Si hubo documentos omitidos, el informe desglosa el motivo por colección con el formato:
`<colección> / omitidos por <motivo>: <recuento>`

### 3. Incidencias registradas

Muestra advertencias no bloqueantes o ajustes automáticos aplicados durante la transformación:
`<incidencia>: <recuento>; ejemplos: <id_1>, <id_2>`
(Se muestran como máximo 5 identificadores de origen de ejemplo, sin datos personales ni importes).

#### Catálogo exhaustivo de incidencias y motivos de omisión en el código

- **`otro_propietario`**: El documento contiene un campo `id_propietario` distinto del `owner_uid` declarado en la cabecera del fichero; se omite por seguridad.
- **`cartera_varias_marcas`**: La hucha tiene activada más de una marca de tipo especial (`es_principal`, `es_suscripciones`, `es_metalico`, `es_interno`). Se aplica la primera marca detectada.
- **`cartera_unica_duplicada`**: Existe más de una hucha activa en el origen con la misma marca exclusiva (`es_principal` o `es_suscripciones`). La primera conserva el tipo y las subsiguientes pasan a tipo `standard`.
- **`cartera_unica_local_existente`**: Ya existe en Aether una cartera local de tipo exclusivo (`primary` o `subscriptions`) no originada por esta importación; la hucha importada se degrada a tipo `standard` para evitar colisión.
- **`aportacion_desconocida`**: El valor de `tipo_aportacion` de la hucha no es `flat`, `porcentaje` ni `resto`. Se asigna `none`.
- **`porcentaje_redondeado`**: El porcentaje de aportación tenía decimales y se redondeó a puntos básicos enteros (0–10000).
- **`subsanar_hucha_invalida`**: El campo `subsanar_con` referencia una hucha inexistente o a sí misma. Se anula la asignación de prestamista.
- **`extra_ultimo_solo_referencia`**: La hucha contiene la clave `extra_ultimo`, que en la aplicación anterior era informativa; se ignora en la lógica contable.
- **`divisa_cartera_cambiada`**: Una hucha previamente importada intenta cambiar su código de divisa; se omite porque las carteras no admiten cambio de divisa tras su creación.
- **`configuracion_cartera_invalida`**: Valores fuera de rango en orden, aportación fija negativa, porcentaje fuera de 0–100 %, meses extra fuera de 1–12, etc.; la hucha se omite.
- **`categoria_id_invalido`**: El identificador de categoría no cumple el formato esperado de categoría personalizada (`^custom_[0-9a-fA-F]{64}$`).
- **`categoria_tipo_invalido`**: El campo `tipo` de la categoría no es `gasto`, `ingreso` ni `ambos`.
- **`categoria_etiqueta_duplicada`**: La etiqueta de la categoría coincide en minúsculas con otra categoría ya existente para la cuenta.
- **`categoria_desconocida_o_incompatible`**: El movimiento hace referencia a un código de categoría no existente o incompatible con el tipo de operación (por ejemplo, categoría de gasto en un ingreso). El movimiento se importa sin categoría.
- **`color_suscripcion_invalido`**: El color no cumple el formato `#rrggbb`. Se sustituye por el color predeterminado (`#6366f1`).
- **`categoria_suscripcion_desconocida`**: La categoría no pertenece al enum permitido. Se asigna a `'otros'`.
- **`suscripcion_valores_invalidos`**: Importe negativo, parte propia superior al total o día de pago fuera de 1–31. La suscripción se omite.
- **`divisa_suscripcion_cambiada`**: Intento de cambiar la divisa de una suscripción previamente importada. Se omite.
- **`frecuencia_desconocida`**: Frecuencia distinta de `mensual`, `trimestral`, `semestral` o `anual`. Se omite.
- **`suscripcion_destino_inexistente`**: La suscripción que se pretendía actualizar ya no existe en la base de datos de destino.
- **`suscripcion_movimiento_invalida`**: Un movimiento asocia un `suscripcion_id` que no existe o el movimiento no es de tipo gasto. Se desvincula la suscripción.
- **`divisa_ajustes_invalida`**: La divisa configurada en `settings.divisa` no está entre las divisas soportadas por la plataforma (`flowt.currencies`).
- **`inicio_periodo_invalido`**: `settings.inicio_periodo` tiene un valor distinto de `'nomina'` o un entero entre 1 y 28.
- **`horas_semanales_invalidas`**: `settings.horas_semanales` no es un entero entre 1 y 80.
- **`umbral_invalido`**: `settings.umbral_compra_pequena` está fuera del rango permitido (100–10000 céntimos).
- **`cifra_destacada_invalida`**: Cadena demasiado larga o formato inválido en `settings.cifra_destacada`.
- **`transferencia_incompleta_o_inconsistente`**: Los movimientos vinculados por un `transfer_id` no forman una pareja válida de gasto e ingreso con el mismo importe positivo, misma divisa y distintas carteras. Ambos movimientos se omiten.
- **`transferencia_descripcion_del_gasto`**: En una pareja de transferencia válida, el concepto y notas registrados en Aether se toman del documento del lado del gasto.
- **`reparto_invalido`**: La estructura de `reparto_aplicado` en un movimiento no es un objeto válido. Se omite el movimiento.
- **`reparto_no_cuadra`**: La suma de los importes repartidos a las carteras en un ingreso no coincide con el importe total del movimiento. La diferencia se asigna automáticamente a la cartera de respaldo (`fallback`).
- **`gasto_sin_hucha`**: Un gasto no indica `hucha_id`. Se asigna automáticamente a la cartera principal (o cartera de resto).
- **`ingreso_sin_reparto_registrado`**: Un ingreso no contiene reparto ni `hucha_id`. Se asigna a la cartera de resto (o cartera principal).
- **`tipo_movimiento_desconocido`**: El tipo de movimiento no es `ingreso` ni `gasto`.
- **`importe_no_positivo`**: El movimiento tiene un importe menor o igual a cero.
- **`importe_invalido` / `importe_fuera_de_rango`**: Formato numérico inválido o importe superior al límite de 10.000 millones de euros (`flowt.max_amount_minor`).
- **`importe_redondeado`**: El importe en origen tenía más de dos decimales y se redondeó al céntimo más cercano.
- **`fecha_ausente_o_invalida`**: La fecha de operación o creación no cumple el formato ISO 8601 UTC.
- **`texto_ausente_o_invalido` / `texto_descriptivo_invalido`**: Cadenas de concepto, nombre o notas vacías o que exceden la longitud máxima permitida.
- **`marca_booleana_invalida`**: Un campo booleano contiene un tipo no booleano.
- **`hucha_referenciada_inexistente`**: Un movimiento, suscripción o deuda hace referencia a un identificador de hucha que no está presente en la importación.
- **`sin_cartera_disponible`**: Se requiere asignar un movimiento a una cartera de respaldo pero la cuenta no tiene ninguna cartera activa disponible.
- **`divisa_movimiento_incompatible`**: La divisa del movimiento no coincide con la divisa de las carteras afectadas.
- **`reparto_sin_asientos`**: La transformación de un movimiento no produjo ningún asiento con importe distinto de cero.
- **`renta_desconocida`**: `renta` o `renta_sugerida` no pertenece al catálogo de la Renta. Se importa sin esa marca.
- **`descarte_referencia_inexistente`**: `duplicados_descartados` o `compensaciones_descartadas` apunta a un movimiento que no se importó. Se omite ese descarte.
- **`regla_categoria_cartera_invalida`**: Una regla de `review_configuration.category_huchas` usa una categoría de gasto desconocida o una hucha inexistente o archivada. Se omite la regla.
- **`reparto_fuera_de_rango`**: Uno de los importes resultantes del reparto supera el límite máximo permitido.
- **`devolucion_deuda_invalida`**: Una devolución de deuda en el reparto de un ingreso indica carteras idénticas, importe no positivo o estructura incorrecta.
- **`devolucion_sin_deuda_conciliable`**: El documento de la hucha deudora indica una deuda menor que cero o con una prestamista incompatible con la devolución histórica.
- **`extra_mes_invalido`**: El mes registrado en la aportación extra del reparto no cumple el formato `YYYY-MM`.
- **`deuda_origen_invalida`**: La deuda declarada en la hucha es menor que cero.
- **`deuda_prestamista_invalida`**: La hucha deudora y la prestamista coinciden.
- **`deuda_apertura_registrada`**: Se ha registrado una transacción de ajuste de saldo cero (`kind: 'adjustment'`) con apuntes en `flowt_wallet_debt_entries` para reproducir el saldo de deuda inicial de la hucha o cubrir amortizaciones históricas.
- **`deuda_prestamista_no_conciliada`**: La prestamista calculada tras los movimientos difiere de la prestamista declarada en la hucha de origen.
- **`compensacion_invalida`**: La estructura de compensación en un movimiento no contiene los campos requeridos (`gasto_id` o `ingreso_id`).
- **`compensacion_importe_invalido`**: El importe especificado en el enlace de compensación no es positivo.
- **`compensacion_detalle_duplicado`**: Existe más de un desglose de compensación para la misma pareja de movimientos.
- **`compensacion_movimiento_no_importado`**: Uno de los movimientos que componen la compensación no fue importado o resultó anulado.
- **`compensacion_local_existente`**: Ya existe en Aether un enlace de compensación entre ambos movimientos no gestionado por el importador.
- **`compensacion_importes_discrepantes`**: El documento de ingreso y el de gasto declaran importes compensados diferentes para la misma pareja. Se adopta el menor.
- **`compensacion_recortada`**: El importe compensado supera el disponible restante del ingreso o del gasto. Se recorta al máximo disponible.
- **`compensacion_sin_disponible`**: Ninguno de los dos movimientos dispone de importe neto suficiente para establecer la compensación.
- **`compensacion_limite_backend`**: El movimiento ha alcanzado el límite máximo permitido de compensaciones (50 por movimiento).
- **`ajuste_conciliacion_registrado`**: Con la opción `--adjust`, se ha emitido un movimiento de ajuste contable para saldar la diferencia detectada en una cartera.
- **`ajuste_fuera_de_rango`**: La diferencia de saldo supera el importe máximo admitido.
- **`cartera_no_conciliable`**: Una hucha fue omitida durante la importación, por lo que no es posible conciliar su saldo.
- **`conciliacion_importe_invalido` / `conciliacion_importe_fuera_de_rango`**: El saldo o deuda declarado en la hucha de origen tiene un formato numérico inválido o fuera de rango.
- **`documento_desaparecido_huchas` / `documento_desaparecido_categorias` / `documento_desaparecido_suscripciones` / `documento_desaparecido_movimientos` / `compensacion_desaparecida`**: Entidades importadas en ejecuciones anteriores que ya no figuran en el fichero JSON exportado.

### 4. Tabla de conciliación por cartera

Presenta la comparativa entre los saldos declarados en Firebase y los saldos reales calculados en Aether:

| Cartera | Divisa | Saldo origen | Saldo reconstruido | Diferencia | Deuda origen | Deuda reconstruida |
| --- | --- | --- | --- | --- | --- | --- |

- **Cartera**: Nombre de la cartera.
- **Divisa**: Código de moneda ISO 4217.
- **Saldo origen**: Saldo declarado en `saldo_acumulado` en Firestore. Si no existía o no era numérico, muestra `No determinable`.
- **Saldo reconstruido**: Suma aritmética de todos los asientos de movimientos con estado `posted` en dicha cartera.
- **Diferencia**: Resta entre el saldo de origen y el saldo reconstruido. Con `--adjust`, refleja `0,00` tras crearse el movimiento de ajuste compensatorio.
- **Deuda origen**: Deuda declarada en `deuda_pendiente` en Firestore (0,00 si estaba ausente).
- **Deuda reconstruida**: Saldo pendiente derivado de los apuntes de `flowt_wallet_debt_entries` vinculados a movimientos contabilizados.

### 5. Totales monetarios

Desglosa los recuentos e importes acumulados:
- **Origen**: Movimientos leídos en Firestore desglosados en ingresos y gastos.
- **Destino**: Movimientos efectivos contabilizados en Aether (incluyendo ingresos, gastos, transferencias y ajustes). Los totales de destino computan todos los movimientos existentes en la cuenta, incluyendo los previos a la importación. Una pareja de transferencia de origen (gasto + ingreso con mismo `transfer_id`) se contabiliza como 1 transferencia en destino.

### 6. Notas informativas

El informe concluye con los principios contables aplicados:
1. El PIN no se importa: su formato no es compatible.
2. Los totales de origen cuentan los documentos ingreso/gasto; una pareja de transferencia se cuenta una vez en destino.
3. Los totales de destino incluyen todos los movimientos contabilizados de la cuenta, también los previos a la importación.
4. Las colecciones sin moneda usan `settings.divisa`, o EUR si falta; no se convierte entre divisas.
5. Un saldo ausente se muestra como no determinable y no se supone cero; una deuda ausente se lee como cero, igual que en la aplicación de origen.
6. Una deuda saldada declarada como cero también puede necesitar apertura para respaldar sus devoluciones históricas.
7. Los datos descriptivos de una transferencia proceden del documento de gasto.

---

## 7. Reglas de transformación por colección

### Huchas (`flowt_wallets`)
- Se ordenan por `orden` y por `id`.
- Tipos de cartera: Se mapean según las banderas booleanas (`primary`, `subscriptions`, `cash`, `internal`). Si no tiene marcas, es `standard`.
- Reglas de asignación: `flat` pasa a `fixed`, `porcentaje` pasa a `percentage` (en puntos básicos), `resto` pasa a `remainder`.
- Divisa: Utiliza la divisa base de la cuenta (`settings.divisa` o `EUR`). No se admite modificar la divisa de una cartera ya creada.
- Subsanar déficit: Si el documento tiene `subsanar_con`, se asocia a la cartera prestamista indicada (`top_up_source_wallet_id`).
- Aportaciones extra: Se extraen `extra_importe` y la lista de meses `extra_meses`.

### Categorías (`flowt_categories`)
- Solo se importan categorías personalizadas cuyo identificador coincida con `custom_[0-9a-fA-F]{64}`. Las 18 categorías estándar del sistema ya existen en Aether y se enlazan mediante su `code`.
- Se mapea `tipo` (`gasto` a `expense`, `ingreso` a `income`, `ambos` a `both`) y se valida que la etiqueta no esté duplicada en la misma cuenta.

### Bancos (`flowt_financial_accounts`)
- Los documentos de `bancos` generan o actualizan registros en `flowt_financial_accounts`.
- Si un movimiento incluye el campo de texto `banco` y dicho banco no figuraba en la colección, se crea la cuenta financiera y se registra en `migration_id_mappings` bajo la entidad `bancos_inferidos`.

### Ajustes (`flowt_user_settings`)
- Se importan `base_currency` (desde `divisa`), `period_start` (`nomina` a `payroll` o día del 1 al 28), `weekly_hours` (1 a 80), `small_purchase_threshold_minor` (desde `umbral_compra_pequena`) y `highlighted_figure` (desde `cifra_destacada`).
- Los campos de PIN se omiten deliberadamente y no participan en el hash de auditoría.

### Suscripciones (`flowt_subscriptions`)
- Se calculan `total_amount_minor` (desde `importe`) y `user_amount_minor` (desde `mi_parte`).
- Frecuencias: `mensual` a `monthly`, `trimestral` a `quarterly`, `semestral` a `semiannual`, `anual` a `annual`.
- Se asocian a la hucha indicada en `hucha_id` si existe, o quedan asignadas a la cartera general de suscripciones de la divisa.

### Movimientos (`flowt_transactions` y `flowt_transaction_entries`)
- Parejas de transferencia: Si dos documentos comparten `transfer_id`, uno es de tipo `gasto` y otro `ingreso`, con idéntico importe y divisa, se fusionan en un único movimiento de tipo `transfer` con dos asientos (+importe en la receptora, -importe en la emisora).
- Ingresos con reparto: Si el documento incluye `reparto_aplicado.saldos`, se genera un asiento por cada hucha especificada. Si la suma de asientos difiere del total, el sobrante o déficit se ajusta contra la cartera de respaldo (`fallback`).
- Devoluciones de deuda: Las devoluciones en `reparto_aplicado.deudas` generan apuntes en `flowt_wallet_debt_entries` con importe negativo.
- Extras de nómina: Los registros en `reparto_aplicado.extras` generan entradas en `flowt_wallet_extra_applications`.
- Movimientos sin hucha: Un gasto sin cartera se asigna a la principal; un ingreso sin reparto se asigna a la cartera de resto.
- Banco y concepto original: El banco indicado se almacena en la clave foránea `financial_account_id` y el concepto original en `original_concept`.

### Compensaciones (`flowt_transaction_compensations`)
- Se emparejan movimientos de ingreso y gasto referenciados en `compensaciones_destinos`, `compensado_por_detalles`, `compensa_movimiento_id` o `compensado_por`.
- Se valida que ambos movimientos compartan divisa, pertenezcan a la cuenta y dispongan de saldo neto amortizable.
- Se limita a un máximo de 50 compensaciones por movimiento.

### Deudas (`flowt_wallet_debt_entries`)
- Si una hucha indica `deuda_pendiente` mayor que cero y no hay movimientos que originen dicha deuda, o si existieron devoluciones históricas que requieren respaldo contable, se registra una transacción de ajuste de saldo cero (`kind: 'adjustment'`, `amount_minor: 0`) con apunte de préstamo en `flowt_wallet_debt_entries`.

---

## 8. Qué ocurre al repetir la importación

La repetibilidad está fundamentada en la tabla `migration_id_mappings`, que relaciona de forma única cada `(source, source_entity, source_id, user_id)` con su fila correspondiente en PostgreSQL:

1. **Documento sin cambios (`unchanged`)**:
   El importador calcula un hash SHA-256 (`SourceValue::hash`) sobre una representación normalizada del documento JSON (omitiendo `updated_at`, ordenando claves y formateando números a 10 posiciones decimales). Si el hash coincide con `source_hash`:
   - No se escribe en la base de datos ni se tocan las marcas de tiempo (`updated_at`).
   - Se mantiene la asignación histórica de los movimientos aunque haya cambiado la prioridad de las carteras.
2. **Documento actualizado (`updated`)**:
   Si el hash cambia pero las propiedades contables fundamentales se mantienen equivalentes:
   - Para movimientos: se actualizan el concepto, categoría, notas, fecha y banco sin anular la transacción.
   - Para carteras, categorías, suscripciones y ajustes: se aplican los cambios sobre la fila existente conservando su identificador UUIDv7.
3. **Movimiento con cambios contables (`reposted`)**:
   Si un movimiento importado anteriormente cambia de tipo, importe, carteras o reparto:
   - La transacción anterior se anula explícitamente (`status = 'voided'`, `voided_at = now()`), revirtiendo su efecto en el saldo y en las deudas.
   - Se contabiliza una nueva transacción con un nuevo UUIDv7.
   - El mapeo en `migration_id_mappings` se actualiza para apuntar a la nueva transacción.
4. **Documento desaparecido de la exportación**:
   - **Sin `--prune`**: Se registra una incidencia en el informe (`documento_desaparecido_<colección>` o `compensacion_desaparecida`), pero el registro en PostgreSQL no se modifica.
   - **Con `--prune`**: Se procesa la eliminación según el tipo de entidad:
     - Movimientos: Se anulan (`status = 'voided'`).
     - Huchas: Se archivan/desactivan (`is_active = false`).
     - Categorías y suscripciones: Se borran lógicamente (`softDeletes`).
     - Compensaciones: Se elimina físicamente el enlace en `flowt_transaction_compensations`.

---

## 9. Límites y restricciones conocidas

1. **Aritmética y divisas**: No se realiza conversión entre divisas bajo ninguna circunstancia. Si una exportación mezcla divisas en una colección que no declara moneda propia, se adopta la divisa base configurada en `settings`.
2. **PIN no recuperable**: El PIN de privacidad configurado en Firebase no se importa debido a diferencias arquitectónicas y de cifrado; debe ser configurado de nuevo por el usuario en Aether.
3. **Validación exclusiva con datos sintéticos**: El importador ha superado todas las pruebas unitarias y de integración contra conjuntos de datos sintéticos representativos. La importación contra datos reales de producción de Firebase no ha tenido lugar y queda supeditada a la decisión del propietario.
4. **Script de exportación**: El script `tools/flowt-export/export.mjs` no ha sido ensayado en este entorno contra la instancia en la nube de Firebase Firestore.
5. **Ajustes de conciliación**: `--adjust` solo crea movimientos compensatorios sobre carteras cuyo saldo de origen sea determinable; nunca generará ajustes sobre saldos ausentes.

### Riesgos aceptados tras la revisión de seguridad

- **Transferencia incoherente en origen**: dos documentos con el mismo `transfer_id` e importes distintos (o una mitad suelta) se importan por separado, como ingreso y gasto, con su incidencia. Refleja lo que hay en el origen; no se corrige ni se aborta.
- **Claves JSON duplicadas**: si el fichero tuviera dos veces la misma clave dentro de un objeto, solo se leería la última. El script de exportación no puede producirlo; no edites el fichero a mano y haz siempre una simulación antes de usar `--prune`.
- **Redondeo de importes con muchos decimales**: el importe se lleva primero a diez decimales y después al céntimo, con el medio hacia arriba. Un valor como `1.00499999999` acaba en 1,01. Los importes de la aplicación de origen tienen dos decimales; los que tengan más se cuentan en el informe.
- **Verificación**: el importador solo se ha probado con datos sintéticos y el script de exportación no se ha ejecutado contra Firebase.
