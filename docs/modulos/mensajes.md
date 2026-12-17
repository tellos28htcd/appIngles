# Mis mensajes (alumno) — 16-dic-2026

Bandeja con todos los avisos que recibe el alumno. Ruta `/mis-mensajes` (`messages.index`), solo rol Alumno.

- **Acceso:** en su perfil, "Mensajes" con el número de no leídos (barra lateral en computadora; menú del icono de perfil en
  celular, con globo sobre el icono). Se actualiza cada minuto (`MessagesLink`).
- **No cambia** las ventanas, el correo ni el push: la bandeja lee la misma tabla `notifications`. Su leído es
  `inbox_read_at`, aparte de `read_at` (ventanas).
- **Se muestran 6 meses** (`StudentInbox::MONTHS`); los más viejos se ocultan, no se borran.
- Alumnos sin usuario: no tienen bandeja (siguen con el correo de la lista de espera).

| Mensaje | Origen | Ventana / correo |
|---|---|---|
| Se liberó un lugar para ti | `WaitlistOffered` | Sí (y push) |
| Cambiamos tu aula | `BookingMoved` | Ventana |
| ¿Vienes a tu clase? (con botones) | `AttendanceConfirmation` | Ventana y push, sin correo |
| Cumpleaños | `StudentBirthday` | Ventana (correo según configuración) |
| Se canceló tu clase (con motivo) | `BookingMessage` `cancelled`, si la cancela el personal | Solo bandeja |
| Cambió tu clase (cómo estaba y cómo quedó) | `BookingMessage` `changed`: hora, aula, modalidad, actividad o reposición | Solo bandeja |
| Cambió la actividad de tu clase (la de antes y la nueva) | `BookingMessage` `reordered`: misma hora, actividad recorrida para no saltarse el avance | Solo bandeja |
| Venció el lugar que te ofrecimos | `BookingMessage` `offer_expired` | Solo bandeja |

Para un aviso nuevo: agregar su clase a `StudentInbox::TYPES` y su texto en `lang/es/messages.php`.

Segunda etapa (no programada): que Recepción escriba mensajes al alumno.
