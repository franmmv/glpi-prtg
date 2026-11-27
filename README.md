# PRTG para GLPI

Plugin para GLPI 12.0.2+ que integra la monitorización de PRTG Network Monitor dentro de **Herramientas → PRTG**, permite gestionar confirmaciones (*acknowledge*) directamente sobre PRTG, asociar categorías ITIL por defecto a cada nodo y crear incidencias en GLPI tanto de forma manual como automática mediante una acción programada.

## Funciones

- **Configuración segura**: URL de la instancia PRTG, clave de API cifrada mediante `GLPIKey` (`Hooks::SECURED_CONFIGS`), opción de verificación de certificado TLS (para certificados autofirmados), tiempo máximo de respuesta y frecuencia de refresco de la pantalla de monitorización.
- **Consola de pruebas**: Botón **Probar conexión** en la configuración que verifica conectividad, autenticación, permisos de confirmación (*acknowledge*), carga de grupos/dispositivos/sensores, estado de la entidad/categoría/grupo y estado de la acción automática `prtgalarms`, mostrando los resultados y errores en tiempo real.
- **Árbol de monitorización en Herramientas → PRTG**: Vista jerárquica (raíz, sondas, grupos, dispositivos y sensores) con estética integrada en GLPI, buscador, filtros (*Todos*, *Solo alertas*, *Con incidencia*), contadores de estado, autorefresco configurable y resumen detallado de cada nodo (incluyendo consulta en vivo de disponibilidad y último mensaje desde PRTG).
- **Categoría ITIL por nodo con herencia**: Permite asignar una categoría ITIL por defecto a cualquier sonda, grupo o dispositivo; los nodos sin categoría propia heredan la de su grupo padre o la categoría general configurada.
- **Incidencias manuales e histórico por nodo**: Permite crear una incidencia pre-rellenada con los datos y alertas de PRTG o añadir un seguimiento si el nodo ya tiene una incidencia abierta, manteniendo un histórico por dispositivo con enlaces directos a las fichas de GLPI.
- **Confirmación de alarmas (*Acknowledge*)**: Actúa sobre PRTG (`/api/acknowledgealarm.htm`) con duraciones predefinidas (1h, 2h, 4h, 8h, 12h, 24h, 48h, 1 semana o indefinido) y mensaje personalizable.
- **Apertura automática de incidencias**: Acción automática `prtgalarms` configurable cada *N* minutos y filtrable por estado/criticidad en PRTG y prioridad mínima del sensor, con opción de añadir seguimiento a incidencias abiertas existentes y confirmar automáticamente la alarma en PRTG.

## Instalación

1. Copia la carpeta `plugins/prtg` dentro del directorio `plugins/` de tu instalación de GLPI.
2. En GLPI, ve a **Configuración → Plugins**, instala y activa **PRTG**.
3. Si GLPI no detecta las nuevas rutas inmediatamente, limpia la caché como usuario del servicio web:
   ```bash
   sudo -u www-data php bin/console cache:clear
   ```
4. Configura el plugin desde **Configuración → Plugins → PRTG** y ejecuta **Probar conexión**.
5. Accede a **Herramientas → PRTG**.
