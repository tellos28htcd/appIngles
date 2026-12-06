# Módulo: Escuelas (tenants)

Fuente: `Información general.xlsx` (pestañas *Configuración Generales* y *Configuración del Plantel*) + diseño white-label + decisiones del 5-oct-2026.

## Actores
- **Administrador plataforma**: único que da de alta, edita, activa y suspende escuelas (RN-18).

## Historias de usuario
1. Como Super Admin quiero dar de alta una escuela con sus datos del plantel, domicilio, datos fiscales y folios iniciales.
2. Como Super Admin quiero configurar la operación del plantel (domingos, aulas, clubes, reservación propia, sesiones máximas).
3. Como Super Admin quiero definir su identidad visual (logo, color primario y de acento) y ver una advertencia si el color no tiene contraste suficiente.
4. Como Super Admin quiero listar, buscar, activar y suspender escuelas.

## Datos (tabla `schools`)
| Grupo | Campo (Excel) | Columna |
|---|---|---|
| Plantel | Clave del Instituto | `code` (único) |
| | Descripción | `name` |
| Domicilio | Calle, Num. Ext., Num. Int., Colonia, Código postal | `street`, `exterior_number`, `interior_number`, `neighborhood`, `postal_code` |
| | Entidad federativa / Localidad | `state_id` → `states`, `municipality_id` → `municipalities` (catálogo INEGI) |
| Contacto y fiscal | Teléfono, RFC, Razón social | `phone`, `rfc`, `legal_name` |
| Folios | Último folio serie A (fiscalizado) / serie B (no fiscalizado) | `last_folio_series_a`, `last_folio_series_b` |
| Marca | Color (+ diseño) | `brand_primary`, `brand_accent`, `logo_path` |
| Operación | Cupo por sesión (análisis RN-21), zona horaria, moneda | `session_capacity` (1–6), `timezone`, `currency` |
| Configuración del plantel | Trabaja los días domingo | `works_sundays` |
| | Programar horario para las aulas | `schedules_classrooms` |
| | Agendar en lista de espera | `books_without_classroom` |
| | Agendar clubes híbridos | `hybrid_clubs` |
| | El alumno requiere progreso para acceder a los contenidos | `requires_progress` |
| | Permitir que los alumnos reserven sus propias sesiones | `self_booking`: no permitir (solo recepción) / día anterior (alumno y recepción) / a cualquier hora |
| | ¿Las sesiones máximas se aplican por…? | `max_sessions_scope`: plantel / alumno |
| | Cantidad máxima de sesiones por alumno | `max_sessions` |
| | Cantidad máxima de club por alumno | `max_clubs` (vacío = sin límite) |
| | Si una actividad agendada no se aprueba | `failed_activity_policy`: eliminar / recorrer |
| Estado | — | `status`: activa / suspendida |

**Pendiente para el módulo de Catálogos:** "¿A partir de cuál lección el alumno puede participar en clubes?" necesita la tabla de lecciones; se agrega ahí como `club_min_lesson_id`.

## Reglas
- Clave única en la plataforma; RFC con formato válido (12 o 13 caracteres) cuando se captura.
- El municipio debe pertenecer a la entidad elegida.
- Color en hexadecimal; aviso (no bloqueo) si el contraste de primary-700 sobre blanco es < 4.5:1.
- Logo PNG/JPG/SVG/WebP, máx. 1 MB, guardado con nombre generado en minúsculas.

## Dudas abiertas
- Opciones de reservación: el Excel dice "antes de las 20:00 del día anterior / 2 h antes" y la imagen del sistema actual "solo 24 h antes / a cualquier hora". Se implementaron las de la imagen.
- "Cantidad máxima de sesiones por alumno": ¿por día, por semana o simultáneas?

## Caducidad del acceso del alumno (5-dic-2026)
- Mi Instituto → "Días sin reservar para que caduque el acceso del alumno" (`schools.access_expiry_days`; vacío = no caduca).
- Solo rol Alumno. Antes de su primera reservación no caduca. Se cuentan los días desde su última reservación (la haga él o Recepción); al pasarlos no puede iniciar sesión y, si estaba dentro, se le cierra la sesión (queda en login_logs como "inactivo").
- Lo renueva con "¿Olvidaste tu contraseña?": al restablecerla se guarda `users.access_renewed_at` y los días vuelven a contar desde ahí.

## Minutos para aceptar el lugar de la lista de espera (5-dic-2026)
- Mi Instituto → "Minutos para aceptar el lugar de la lista de espera" (`schools.waitlist_offer_minutes`; 10 por omisión, de 1 a 10).
- Al liberarse un lugar se le aparta al primero de la lista de espera; si no lo acepta en esos minutos, se cancela y pasa al siguiente (detalle en docs/modulos/agenda.md).
- Avisos push (PWA genérica "AppIngles", `public/manifest.webmanifest` y `public/sw.js`): en cada servidor se generan una vez las llaves con `php artisan webpush:vapid` (quedan en .env: `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`; `VAPID_SUBJECT=mailto:…`). Sin llaves no se manda push (quedan correo y sistema). Requiere HTTPS y el cron de `schedule:run` cada minuto.
