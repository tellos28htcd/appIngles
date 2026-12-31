# Módulo: Ficha Académica (Alumnos → Expedientes)

Decisiones del 30-dic-2026. Referencia: Excel "IQN4 AA Ficha académica". Icono en cada alumno; la ven los roles que consultan
expedientes de su escuela. Solo en pantalla (sin PDF).

- Es la Ficha técnica (`TechnicalSheet`, vista compartida `partials/sheet-sections`) más el expediente y los indicadores
  (`App\Actions\Students\AcademicSheet`).
- **Datos de pago**: solo administrador y Servicios escolares (`StudentPolicy::viewPayments`). Importe mensual, inversiones y forma de
  pago quedan "Sin registro" hasta Cobranza. La contraseña de la plataforma no se guarda ni se muestra.
- **Plazo**: vigente, fuera de plazo o en solicitud de ausencia (solo alumnos activos o en pausa).
- **Horas**: cada reservación es una hora; incluye clubs y entrega de material, igual que las prácticas por mes.

| Indicador | Cálculo |
|---|---|
| AAC / TAR / TAP / %AGA | Última actividad, hechas, pendientes y porcentaje de la ruta de prácticas de la escuela |
| TAE | 6.76 ÷ 7 × HRP |
| IARP | 6.76 ÷ 7 × actividades hechas en su curso ÷ HRP |
| TCH | Clubs hechos (hasta los requeridos) ÷ requeridos |
| HR | Todas las reservaciones sin lista de espera |
| HA, HC, HNA / IA | Asistidas, canceladas y faltas / asistidas ÷ las tres |
| HRP / HRC | Asistidas de práctica, mentoría y presentación / de clubs |
| TDES / TDA | Días desde el inicio sin ausencias (hasta hoy, baja o graduación) / días distintos asistidos |
| FEF | Fecha proyectada del último libro (Ficha técnica: inicio + 363 + ausencias) o la real |
| DEPFS / DTDA | FEF − fin de curso / hoy (o graduación) − fin de curso |

Pendiente: franja de seguimiento (motivo de llamada) en el módulo de Seguimiento.
