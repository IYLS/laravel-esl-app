# Plan de Implementación — Tracking Completo e Informe de Línea de Tiempo en `/student/dashboard/{unit}`

## 1. Decisiones Confirmadas y Estrategia de 3 Ramas

```mermaid
flowchart LR
    M["main (331ecd7)"] --> D["feature/docker-ci (Solo Docker)"]
    M --> TL["origin/feature/tracking-timeline (de44fef)"]
    TL --> F["feature/tracking-timeline (Cambios del proyecto, SIN Docker)"]
    D --> QA["qa (Fusión local: Docker + Proyecto para pruebas)"]
    F --> QA
    F -. "PR limpio a main (sin Docker)" .-> M
```

- **3 Ramas separadas:**
  1. **`feature/docker-ci`**: únicamente configuración de Docker y `.gitignore`.
  2. **`feature/tracking-timeline`**: parte de `origin/feature/tracking-timeline` (`de44fef`, sin Docker). Todos los cambios del requerimiento se desarrollan aquí.
  3. **`qa`**: fusiona `feature/docker-ci` + `feature/tracking-timeline` para probar en `http://localhost:8001` sobre la BD local restaurada.
- **Controles de video estilo HTML5 nativo:** barra oscura traslúcida integrada dentro del propio marco `16:9` del `<video>` (con soporte en Fullscreen y fallback a `controls` nativo si no hay JS), incluyendo `Play/Pause`, `Stop` (`0:00`), `Rewind (-10s)`, `Forward (+10s)`, barra de progreso/seek, tiempo, volumen y pantalla completa.
- **Alcance del Excel de Línea de Tiempo:** todas las unidades del grupo y sus ejercicios interactivos, con las pestañas **`Por Unidad e Intento`**, **`Línea de Tiempo Eventos`** y **`Notas`**.
- **Tiempo en Feedback:** pestañas de feedback colapsadas tras `Check` / `Try again` hasta el clic del estudiante, midiendo aperturas y segundos exactos por tipo (`Directive`, `Explanatory`, `Elaborative`, `Knowledge of Correct Response`).

---

## 2. Diseño de Base de Datos (`ALTER TABLE` Seguros + Tabla de Eventos)

Aplicaremos los `ALTER TABLE` directamente sobre `tracking` y `tracking_feedback_usage` para tener métricas de primer nivel en las tablas principales, combinados con `student_interaction_events` para la secuencia cronológica de clics (video, resets intermedios/sin envío y aperturas post-intento).

> [!IMPORTANT]
> **Doble seguridad ante Rollback:**
> 1. **Rollback con `php artisan migrate:rollback`:** ambas migraciones implementan `down()` completo para revertir columnas, claves foráneas y tabla nueva dejando el esquema idéntico al de `backup.sql`.
> 2. **Rollback solo de código (dejando la BD con los cambios nuevos):** todas las columnas añadidas con `ALTER TABLE` son `NULL` o tienen `DEFAULT` a nivel de motor PostgreSQL (`'check'` / `0`), y todas las FK usan `ON DELETE CASCADE` / `ON DELETE SET NULL`, por lo que el código actual de `main` sigue insertando, consultando y eliminando registros sin ningún error.

### 2.1. Migración 1: `add_timeline_fields_to_tracking_and_feedback_usage`

- **`ALTER TABLE tracking`:**
  - `unit_id`: `unsignedBigInteger()->nullable()->index()`, FK `units(id) ON DELETE SET NULL` + **backfill automático** poblando `unit_id` desde `exercises -> sections -> unit_id` para los 38.743 intentos históricos.
  - `submit_action`: `string(20)->default('check')` (`'check'` en primer envío / históricos; `'try_again'` en reintentos).
  - `reset_count`: `unsignedInteger()->default(0)` (cantidad de clics en `Reset` previos a ese envío).
- **`ALTER TABLE tracking_feedback_usage`:**
  - `time_spent_seconds`: `unsignedInteger()->default(0)` (segundos acumulados de interacción con ese tipo de feedback en esa pregunta e intento, simétrico a `tracking_help_usage.time_spent_seconds`).

### 2.2. Migración 2: `create_student_interaction_events_table`

| Columna | Tipo | Nulabilidad / Default | Propósito |
|---|---|---|---|
| `id` | `bigIncrements` | PK | Identificador del evento |
| `user_id` | `unsignedBigInteger` | `NOT NULL`, FK `users(id) ON DELETE CASCADE` | Estudiante |
| `unit_id` | `unsignedBigInteger` | `NOT NULL`, FK `units(id) ON DELETE CASCADE` | Unidad activa (`/student/dashboard/{unit}`) |
| `exercise_id` | `unsignedBigInteger` | `NULL`, FK `exercises(id) ON DELETE SET NULL` | Ejercicio activo al momento del clic |
| `question_id` | `unsignedBigInteger` | `NULL`, FK `questions(id) ON DELETE SET NULL` | Pregunta asociada (en feedback) |
| `tracking_id` | `unsignedBigInteger` | `NULL`, FK `tracking(id) ON DELETE SET NULL` | Intento (`tracking.id`) vinculado |
| `attempt_number` | `unsignedInteger` | `NOT NULL DEFAULT 1` | Intento de contexto (`1`, `2`, ...) |
| `event_category` | `string(30)` | `NOT NULL` | `'video'` \| `'exercise'` \| `'feedback'` |
| `event_type` | `string(40)` | `NOT NULL` | `'play'`, `'pause'`, `'stop'`, `'rewind'`, `'forward'`, `'check'`, `'try_again'`, `'reset'`, `'directive'`, `'explanatory'`, `'elaborative'`, `'knowledge'` |
| `duration_seconds` | `unsignedInteger` | `NULL` | Duración en segundos de la sesión de feedback |
| `video_time_from` | `decimal(8,2)` | `NULL` | Segundo origen del video |
| `video_time_to` | `decimal(8,2)` | `NULL` | Segundo destino (`rewind`, `forward`, `stop` → `0.00`) |
| `metadata` | `json` | `NULL` | Metadatos opcionales (`video_target`: `'unit'` \| `'exercise'`) |
| `occurred_at` | `timestamp` | `NOT NULL` | Fecha/hora exacta del clic |
| `created_at` / `updated_at` | `timestamps` | `NULL` | Timestamps Eloquent |

*(Índices en `(user_id, unit_id, occurred_at)`, `(exercise_id, user_id)` y `(tracking_id)`, más actualización de `Tests\Concerns\BuildsTrackingSchema` para tests en SQLite).*

---

## 3. Plan de Ejecución por Steps (1 Step por Prompt)

> [!TIP]
> Ejecutaremos **un solo Step por turno/prompt**. Al terminar cada Step verificaremos su entregable en local y nos detendremos para tu visto bueno antes de pasar al siguiente.

### Step 1 — Preparación de las 3 Ramas Git (`feature/docker-ci`, `feature/tracking-timeline`, `qa`)
- **Alcance:**
  - Dejar `feature/docker-ci` limpia solo con la configuración de Docker y `.gitignore`.
  - Crear la rama `feature/tracking-timeline` desde `origin/feature/tracking-timeline` (`de44fef`, verificando `0` archivos de Docker respecto a `main`) y guardar en ella `docs/IMPLEMENTATION_PLAN_TIMELINE_TRACKING.md`.
  - Crear la rama `qa` fusionando `feature/docker-ci` + `feature/tracking-timeline` y dejarla activa en el workspace.
- **Verificación de cierre del Step 1:** `git diff --stat main..feature/tracking-timeline` sin archivos Docker, contenedores arriba y botón base **Export Interactions** visible en `http://localhost:8001/tracking/index`.

---

### Step 2 — Migraciones (`ALTER TABLE` + Tabla de Eventos) y Modelos Eloquent
- **Alcance (en `feature/tracking-timeline` → merge a `qa`):**
  - Crear `add_timeline_fields_to_tracking_and_feedback_usage.php` (con backfill de `tracking.unit_id`) y `create_student_interaction_events_table.php`.
  - Crear modelo `app/Models/StudentInteractionEvent.php` y actualizar `app/Models/Tracking.php` (`unit_id`, `submit_action`, `reset_count`, relaciones `unit()` y `events()`) y `app/Models/TrackingFeedbackUsage.php` (`time_spent_seconds`, accessor `formatted_time`).
  - Actualizar `Tests\Concerns\BuildsTrackingSchema`.
- **Verificación de cierre del Step 2:** ejecutar `php artisan migrate`, probar `php artisan migrate:rollback --step=2` y volver a migrar sobre `laravel_esl_dev` comprobando en PostgreSQL que los 38.743 intentos históricos conservan sus datos y tienen `unit_id` poblado.

---

### Step 3 — Backend de Captura (`TrackingController`, `StudentController`, Rutas y Tests de API)
- **Alcance (en `feature/tracking-timeline` → merge a `qa`):**
  - En `routes/web.php`: registrar `POST /student/interactions/batch` (`student.interactions.batch`, middleware `student`).
  - En `app/Http/Controllers/TrackingController.php`:
    - Actualizar `store()` para persistir `unit_id`, `submit_action` (`check` | `try_again`), `reset_count`, `time_spent_seconds` en `TrackingFeedbackUsage`, registrar el evento de envío, vincular eventos previos sin `tracking_id` del ejercicio y devolver `tracking_id` en el JSON.
    - Implementar `storeInteractionsBatch()` para persistir lotes de eventos (`video`, `reset`, `feedback` post-intento) y acumular `open_count` + `time_spent_seconds` en `tracking_feedback_usage` cuando el estudiante revisa feedback después de su último intento.
  - En `app/Http/Controllers/StudentController.php`: pasar `attemptsByExercise` a la vista `student.show`.
  - Crear `tests/Feature/StudentInteractionTrackingTest.php`.
- **Verificación de cierre del Step 3:** suite `StudentInteractionTrackingTest` pasando al 100% en PHPUnit dentro del contenedor Docker.

---

### Step 4 — Frontend en `/student/dashboard/{unit}` (Controles Nativos de Video, `Try again`, `Reset` y Cronómetro de Feedback)
- **Alcance (en `feature/tracking-timeline` → merge a `qa`):**
  - `resources/views/student/show.blade.php`: inyectar `window.studentTrackingContext` y wrapper `.esl-video-wrapper` en el reproductor.
  - `public/js/modules/videoHandler.js` *(y espejo en `resources/js/modules/`)*: barra de controles integrada de estética nativa HTML5 (`Play/Pause`, `Stop`, `Rewind -10s`, `Forward +10s`, seek bar, tiempo, volumen y fullscreen) conectada a `InteractionTracker` + detección deduplicada de seek/ended.
  - `resources/views/layouts/tracking/tracking_buttons.blade.php` y `resources/views/feedback/question.blade.php`: quitar borrado de feedback en `Reset`, estado inicial `Try again` si ya hay intentos previos, tabs de feedback colapsados inicialmente y campos ocultos `*_time[qid]`.
  - `public/js/student-exercises.js` *(y espejos en `resources/js/modules/`)*: módulo `InteractionTracker` (batch debounced + `sendBeacon`/`keepalive`), cronómetro de tiempo por tipo de feedback, captura de `try_again` y `reset`, desbloqueo de `Reset` en Dictation Cloze, limpieza de inputs ocultos entre intentos y registro explícito de preguntas sin responder.
- **Verificación de cierre del Step 4:** prueba interactiva en `http://localhost:8001/student/dashboard/{unit}` verificando visualmente los controles del video, `Reset`, `Try again` y feedback, confirmando los registros guardados en PostgreSQL / pgAdmin.

---

### Step 5 — Exportación Excel de Línea de Tiempo, Vistas de Docente y Suite Completa de Tests
- **Alcance (en `feature/tracking-timeline` → merge a `qa`):**
  - Actualizar `app/Exports/InteractionTimelineExport.php`:
    - **Pestaña `Por Unidad e Intento`**: filas por `(Estudiante, ID, Unidad, Intento)` cubriendo todas las unidades y ejercicios interactivos; bloque de clics de video (`play`, `pause`, `stop`, `rewind`, `forward`); y por ejercicio: acción (`CHECK` / `TRY AGAIN` / `SOLO RESET`), clics `TRY AGAIN`, clics `RESET`, **selección del estudiante por cada pregunta (`P1: ... | P2: ...`)**, `BUENAS`, `MALAS`, `TIEMPO`, `FECHA/HORA`, aperturas y **tiempo por cada tipo de feedback** (`Directive`, `Explanatory`, `Elaborative`, `Knowledge`, `Total`).
    - **Pestaña `Línea de Tiempo Eventos`**: flujo cronológico evento por evento con fecha/hora exacta, unidad, stage, ejercicio, intento, acción, selección/detalle y duración/posición de video.
    - **Pestaña `Notas`**: documentación actualizada del reporte.
  - Añadir `app/Exports/Sheets/FeedbackTimeSheet.php` en `app/Exports/ExportTracking.php` y mostrar tiempos de feedback, `submit_action`, `reset_count` y eventos de video en `resources/views/tracking/show.blade.php` y `resources/views/components/feedback-interactions-table.blade.php`.
  - Actualizar `InteractionTimelineExportTest` y `ExportTrackingTest`.
- **Verificación de cierre del Step 5:** toda la suite PHPUnit en verde + descarga y validación del Excel real desde `http://localhost:8001/tracking/index`.
