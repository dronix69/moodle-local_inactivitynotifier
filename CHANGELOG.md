# Changelog

## 1.1.0 — 2026-12-17

- Compatibilidad declarada para Moodle 4.5 a 5.3 y PHP 8.2+.
- Proveedor de privacidad completado con `core_userlist_provider` (`get_users_in_context()` y `delete_data_for_users()`).
- Nuevo proveedor de mensajería `inactivity_notification_popup` para garantizar que el modo “Solo popup” no envíe correos.
- El cuerpo de texto plano de las notificaciones ya no incluye etiquetas HTML ni entidades.
- La salida de cron dejó de registrar nombres y correos de estudiantes; solo registra IDs internos.
- Validación de configuración positiva para días de inactividad, frecuencia de recordatorio y retención.
- Eliminado índice redundante `userid_courseid`; se mantiene `userid_courseid_timesent`.
- Añadidas pruebas PHPUnit para tarea programada, modos de notificación, plantillas y privacidad.
- CI actualizado para Moodle 4.5, 5.0, 5.1, 5.2 y 5.3 con PHP 8.2, 8.3 y 8.4, PostgreSQL 17 y MariaDB 11.4.
