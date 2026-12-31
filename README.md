# SmartGate

Aplicación Laravel 13, Livewire 4 y MySQL/MariaDB para administrar RFID y consultar eventos de control de acceso. Interfaz en español, permisos con **Spatie Permission**, bitácora con **Spatie Activitylog** y respaldos con **Spatie Backup**.

## Funciones

- Autenticación sin registro público, limitación de intentos y usuarios con roles Administrador, Operador y Auditor. Un administrador puede crear roles nuevos (**Usuarios y roles › + Nuevo rol**) y editar los permisos y las empresas de cada rol.
- Personal local e importación paginada desde HikCentral Professional 3.0.0.
- **Administrativos > Empresas** permite consultar, crear, editar y eliminar empresas con permisos separados. Las altas y bajas siguen reservadas a Administrador. Los cambios se consultan en **Auditorías > Empresas**.
- Las personas y las tarjetas RFID sin asignar se registran con una empresa; los vehículos de empresa tienen una empresa directa. Los vehículos personales heredan la empresa de la persona en su asignación RFID vigente. Cada rol ve únicamente las empresas asignadas; un rol sin empresas no ve datos de empresa y Administrador conserva acceso total. La configuración global, las integraciones, sus logs y los respaldos son exclusivos de Administrador.
- La ubicación de una empresa es opcional y admite una dirección, coordenadas en formato `latitud, longitud` o un enlace HTTPS de Google Maps (incluido el enlace corto de **Compartir**). **Ver en Google Maps** abre la ubicación en una pestaña nueva, sin requerir una clave de API.
- Administrativos > Grupos permite consultar y buscar los grupos recibidos de interfazH y HikCentral, con su grupo padre, origen, ID externo y número de personas asignadas directamente.
- Vehículos con placa, marca, modelo, versión, color y número económico, año y fotografía opcionales (con imagen predeterminada), tarjetas decimales conservadas como texto y asignaciones históricas persona/vehículo.
- Eliminar un vehículo lo oculta en SmartGate y conserva su historial y placa; revoca todas sus asignaciones RFID, incluidas las compartidas con personas, y libera el RFID reservado localmente. Las bajas en los equipos donde SmartGate envió esas tarjetas se procesan en cola. HikCentral no se modifica: las tarjetas pueden seguir activas allí y se deben conciliar antes de reutilizarlas. Las sincronizaciones no vuelven a importar el vehículo eliminado.
- Los enlaces Personal y Vehículos del bloque Operativos muestran solo registros activos. El bloque Inactivos contiene **Resumen de inactivos** (cuántas personas, vehículos, RFID y grupos están inactivos; un RFID está inactivo si no tiene asignación vigente, ya sea eliminado de HikCentral, revocado o nunca asignado), Personal inactivo, Vehículos inactivos, **RFID inactivos** y **Grupos inactivos** (eliminados de HikCentral). Los botones para desactivar o reactivar personas y vehículos requieren sus permisos respectivos, independientemente de edición.
- Se conservan los movimientos históricos de personas y vehículos inactivos.
- En Eventos de vehículos, la segunda columna muestra tipo, características, placa y, en la cuarta línea, número económico para vehículos de empresa o personas vinculadas mediante asignaciones RFID vigentes y visibles para vehículos personales. Si falta ese dato, la cuarta línea queda vacía.
- Cada vehículo se clasifica como Personal o De la empresa desde su formulario; en Operativos, el menú Vehículos agrupa el listado general y enlaces para cada tipo de vehículo activo. Los vehículos sin clasificar permanecen visibles en el listado general hasta que se editen.
- La vista de vehículos personales muestra las personas vinculadas mediante asignaciones RFID vigentes y visibles para el usuario, en lugar del número económico.
- Al editar un vehículo personal, **Persona responsable de los RFID** permite vincular una persona activa a sus tarjetas locales vigentes, incluidas las autoasignadas desde HikCentral sin persona. Requiere `vehicles.edit` y `rfid.assign`; conserva las asignaciones y movimientos anteriores y no modifica HikCentral ni envía permisos a equipos. Si una tarjeta tiene envíos registrados a equipos, se debe revocar y asignar de nuevo desde RFID. «Sin cambios» conserva los responsables existentes.
- Alta y revocación RFID en cola, confirmación individual por equipo y reintentos visibles.
- En Operativos, RFID permite registrar tarjetas sin asignarlas mediante un botón y modal. Asignaciones RFID mantiene el historial, revocaciones y confirmaciones; su botón Añadir asignación abre un modal para seleccionar un RFID previamente registrado, una persona y opcionalmente un vehículo y dispositivos. Un RFID se asigna a una persona, a una persona con su vehículo **personal**, o a un vehículo **de la empresa** sin persona; en este último caso la asignación es solo local, porque los equipos requieren un usuario al que ligar la tarjeta.
- El menú RFID incluye el catálogo general y vistas por asignaciones vigentes a personas o vehículos y sin asignar. Una tarjeta vinculada a un vehículo aparece solo en Vehículos, aunque su asignación incluya una persona; una tarjeta sin asignación vigente aparece en Sin asignar, incluso si sigue reservada para HikCentral y no está disponible para reutilizarse.
- El formulario de asignaciones permite buscar personas por nombre y muestra solo tarjetas disponibles y vehículos sin RFID vigente. Al dar de alta un vehículo en HikCentral o sincronizar sus tarjetas, SmartGate crea su asignación local sin persona ni envío a equipos, incluso si es personal o aún no está clasificado. Para vehículos ya registrados, esto ocurre al sincronizar tarjetas; las asignaciones revocadas no se reactivan automáticamente.
- Consulta incremental de eventos ISAPI, deduplicación y cursor actualizado solo al completar todas las páginas.
- Seguimiento por persona, vehículo, dispositivo, RFID y fechas; exportación CSV auditada.
- En **Panel > Movimientos y reportes**, las búsquedas de personas y vehículos muestran el historial de la entidad seleccionada por fechas y dispositivo, incluidos cambios de RFID; solo se muestran eventos de dispositivos autorizados. El catálogo general conserva el filtro de RFID exacto y la exportación CSV requiere `reports.export`.
- **Administrativos > Áreas** permite crear y editar áreas y subáreas por empresa y asignar cada lector a un área de la empresa de su dispositivo. Sus permisos independientes son `areas.view` (consultar áreas y ocupación), `areas.create`, `areas.edit` y `areas.assign` (asignar lectores); las acciones implican consulta. Aparecen en **Usuarios y roles**, bajo Áreas. La migración conserva el acceso anterior de roles y usuarios con permisos de movimientos o edición de dispositivos, sin reemplazar sus demás permisos. Una entrada sitúa al identificador en el área del lector; una salida lo sitúa en el área superior o en el exterior si es principal. Los totales incluyen todas las subáreas. Cambiar el área superior recalcula la ocupación con la nueva jerarquía. Para cambiar la empresa, el área no debe tener subáreas ni lectores asignados: su ocupación estimada comienza de nuevo y el historial de asignaciones permanece vinculado a la empresa anterior. Cambiar la empresa de un dispositivo desasigna sus lectores. Configure el sentido y las parejas en Dispositivos, y asigne la misma área a ambos lectores de cada pareja.
- La ocupación es una estimación, no una confirmación de presencia: solo considera pasos autorizados con identidad y sentido conocidos, posteriores a la configuración del lector, usando la agrupación del panel. Una lectura de vehículo no implica que su persona asignada esté dentro. Los identificadores sin movimientos configurados tienen ubicación desconocida y no se cuentan. Las lecturas omitidas o agrupadas y los eventos tardíos pueden alterar la estimación; corregir el sentido o cambiar las parejas de lectores puede cambiar los conteos anteriores.
- El menú **Auditorías** separa inicios y cierres de sesión (incluidos intentos fallidos) de las altas, bajas y cambios registrados por catálogo: personas, vehículos, dispositivos, grupos, tarjetas RFID, asignaciones, usuarios y roles. **Roles** incluye cambios de asignación a usuarios. **Todas las operaciones** conserva la bitácora completa, incluidas importaciones, lecturas, exportaciones y respaldos. Solo se puede consultar con `audit.view`.
- ZIP cifrados de base de datos y archivos privados, programación de limpieza y monitoreo.

## Requisitos e instalación

PHP 8.4 o superior para las dependencias fijadas (validado con PHP 8.5), Composer 2, Node compatible con Vite 8 (20.19+ de la rama 20 o 22.12+), MySQL 8 o MariaDB compatible. Extensiones PHP habituales de Laravel, PDO MySQL, cURL, mbstring, XML, ZIP y fileinfo. `mysqldump` debe estar disponible para los respaldos.

### Instalador para un servidor nuevo

[deploy/install.sh](deploy/install.sh) prepara un servidor Ubuntu desde cero. Valida requisitos, crea `.env` (incluye `APP_KEY` y `BACKUP_ARCHIVE_PASSWORD`), instala dependencias, compila la interfaz, ajusta permisos de `storage/` y `bootstrap/cache/`, aplica migraciones y configura Apache y Supervisor (worker y programador). El administrador inicial se crea de forma interactiva con `--admin-email` o con el comando indicado al finalizar.

```bash
sudo deploy/install.sh --create-db --admin-email admin@su-dominio.com --domain smartgate.su-dominio.com
```

Opciones principales: `--dir`, `--repo`, `--branch`, `--web-user`, `--db-host/--db-name/--db-user/--db-password`, `--https`, `--install-packages`, `--skip-apache` y `--skip-supervisor`. Ejecute `deploy/install.sh --help` para la lista completa.

Para crear la primera cuenta después de instalar, sin reinstalar ni modificar `.env`, migraciones, Apache o Supervisor:

```bash
sudo deploy/install.sh --create-admin --admin-email admin@su-dominio.com --admin-name "Administrador"
```

Este modo reutiliza `smartgate:admin` y solicita la contraseña de forma interactiva (mínimo 12 caracteres). La cuenta tiene el rol Administrador y es visible, salvo si usa un identificador reservado. No reemplaza cuentas existentes ni restablece permisos de roles cuando ya hay usuarios. Use `--dir` y `--web-user` si la ruta o el usuario de PHP son distintos.

### Actualización de un servidor existente

1. En una ventana de mantenimiento, ponga el sitio en mantenimiento con `sudo -u www-data php artisan down` **antes de copiar o cambiar el código**, y pause el programador y el worker. Use el usuario web y los servicios que correspondan a su servidor. Guarde y verifique un respaldo de la base de datos, `.env`, `storage/` y la versión anterior.
2. Despliegue la versión nueva completa, incluidos ambos archivos `*.lock`, sin reemplazar `.env`, `storage/` ni el `vendor/` existente. El actualizador instala las dependencias fijadas y genera `public/build`; no necesita copiar los activos compilados desde otra máquina.
3. Desde el directorio de SmartGate, ejecute:

   ```bash
   sudo deploy/install.sh --update --backup-confirmed
   ```

   Use `--dir` si apunta a otra ruta, `--web-user` si no usa `www-data`, o `--name` si los programas de Supervisor no tienen el prefijo `smartgate`. Con `--skip-supervisor` debe detener y volver a iniciar el worker y el programador por su cuenta. Ejecute el actualizador en un solo servidor a la vez; en instalaciones con varios nodos, mantenga fuera de servicio los demás durante la actualización.

El actualizador conserva `.env`, incluidos `APP_KEY`, la conexión de base de datos y la URL. No reconfigura Apache ni Supervisor, no vuelve a crear usuarios ni sincroniza permisos existentes. Aplica solo las migraciones pendientes, reconstruye las cachés, verifica el arranque por consola y vuelve a habilitar el sitio. Si falla después de activar el mantenimiento, lo deja activo: corrija el error antes de reintentar o restaurar el respaldo. No use `migrate:fresh` en producción. Después de actualizar, compruebe `/login` y el panel desde el navegador.

Si Laravel informa que `bootstrap/cache` no existe o no es escribible, el instalador y el actualizador preparan ese directorio antes de ejecutar Artisan. Para reparar solo la caché de una instalación existente, ejecute desde la raíz de SmartGate (sustituya `www-data` por el usuario y el grupo con los que corre PHP en su servidor):

```bash
sudo install -d -o www-data -g www-data -m 2770 bootstrap/cache
sudo find bootstrap/cache -maxdepth 1 -type f -name '*.php' \
    -exec chown www-data:www-data {} + -exec chmod 660 {} +
sudo -u www-data php artisan package:discover
```

Los permisos anteriores dan acceso al usuario de PHP, no necesariamente al usuario de su sesión SSH. En producción, revise las migraciones con `sudo -u www-data php artisan migrate:status` y, si hay migraciones pendientes, aplíquelas con `sudo -u www-data php artisan migrate --force` después de verificar el respaldo y durante la ventana de mantenimiento. Si usa `deploy/install.sh --update`, el actualizador aplica las migraciones por su cuenta. No ejecute Artisan como `root` ni dé permisos `777` al proyecto.

### Instalación manual

```bash
composer install
cp .env.example .env
php artisan key:generate
npm ci
npm run build
```

Cree una base de datos **exclusiva de la aplicación**, configure `DB_*` con un usuario de privilegios limitados y luego ejecute:

```bash
php artisan migrate --seed
php artisan smartgate:admin admin@su-dominio.com --name="Administrador"
```

El comando solicita una contraseña de al menos 12 caracteres; no existen contraseñas predeterminadas. La semilla crea roles y permisos, no usuarios de demostración. Mantenga `.env` y `APP_KEY` fuera del control de versiones.
El usuario `amacias@requinsoft.com` se oculta en las pantallas de usuarios y auditoría sin desactivarlo ni borrar sus registros. Cambie `SMARTGATE_HIDDEN_ADMIN_EMAIL` únicamente si debe ocultarse otra cuenta.
La tabla `users` incluye el booleano `visible` (predeterminado: `true`). Una cuenta con `visible = false` no aparece ni puede editarse desde la tabla de usuarios, pero conserva su inicio de sesión y permisos. La migración marca como no visibles las cuentas reservadas existentes; su ocultamiento previo en usuarios y auditorías se mantiene.
La cuenta administrativa `sa` también está oculta en usuarios y auditorías; sus registros se conservan. Se inicia sesión escribiendo `sa` en «Usuario o correo electrónico». Cuando una cuenta tiene `must_change_password` activo, solo puede cambiar su contraseña o cerrar sesión: el panel, las acciones Livewire, los reportes y las fotos permanecen bloqueados hasta guardar una contraseña nueva de al menos 12 caracteres, confirmando la actual. Las contraseñas iniciales se establecen al crear la cuenta, nunca en el código ni en las semillas.

Para desarrollo: `php artisan serve`. En producción sirva únicamente `public/` mediante HTTPS, use `APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true` y configure el correo. No publique el directorio raíz ni el almacenamiento de respaldos.

El inicio de sesión y el panel comparten la paleta azul marino y beige definida en [app.css](resources/css/app.css). Después de modificarla, regenere los estilos con `npm run build`.

El usuario del servidor web y el de los workers necesitan escritura en `storage/` y `bootstrap/cache/`. Las fotografías de vehículos se guardan en el almacenamiento privado y solo las sirve la aplicación a usuarios con permiso para consultarlos y acceso a la empresa correspondiente. Use un grupo compartido y permisos adecuados, no permisos globales `777`. Si ejecuta Artisan con otro usuario, asegure que los logs creados por ambos sigan siendo escribibles.

## Colas y programación

### Host virtual Apache local

Se incluye `deploy/apache/smartgate.conf` para `http://smartgate.localhost`, con
DocumentRoot limitado a `public/`, sin listado de directorios y logs separados.
Apache debe tener PHP y `mod_rewrite` habilitados. Para instalar y activar:

```bash
sudo install -m 644 deploy/apache/smartgate.conf /etc/apache2/sites-available/smartgate.conf
sudo a2ensite smartgate.conf
sudo apache2ctl configtest && sudo systemctl reload apache2
```

Configure `APP_URL=http://smartgate.localhost` y ejecute `php artisan config:clear`.
Los dominios `.localhost` normalmente resuelven a loopback sin editar hosts; si
su sistema no lo resuelve, agregue `127.0.0.1 smartgate.localhost` a `/etc/hosts`.
Este sitio es HTTP de desarrollo local; para producción configure un dominio
real y TLS. La base de datos debe estar configurada y migrada para iniciar sesión.

Las integraciones y los respaldos no se ejecutan dentro de la petición web. Configure Supervisor/systemd para mantener un worker y cron para el scheduler:

```bash
php artisan queue:work --sleep=3 --tries=3 --timeout=1800
# Cron, cada minuto, con la ruta real de instalación:
* * * * * cd /ruta/smartGate && php artisan schedule:run >> /var/log/smartgate-scheduler.log 2>&1
```

Como alternativa a configurar el worker y cron por separado, use [el ejemplo de Supervisor](deploy/supervisor/smartgate.conf). Ajuste la ruta y el usuario según su instalación. Si usa el programador de Supervisor, no configure también el cron de SmartGate.

`DB_QUEUE_RETRY_AFTER` debe ser mayor que el timeout máximo (predeterminado: 1860 segundos). Al desplegar cambios ejecute `php artisan queue:restart`. Los estados `pending`, `applied`, `failed` y `cancelled` son distintos: **una solicitud en cola no significa éxito remoto**.

Revise `php artisan queue:failed`, la pantalla de auditoría, el error del equipo y los logs privados. El botón Reintentar vuelve a encolar una operación RFID fallida. Para trabajos fallidos de lectura/importación use `php artisan queue:retry ID` después de resolver la causa. No ejecute simultáneamente reintentos masivos y correcciones manuales en equipos.

## HikCentral Professional 3.0.0

Referencia de implementación: [RequinSoft/interfazH](https://github.com/RequinSoft/interfazH), firma Artemis y consultas de personal, grupos, tarjetas y fotos. La sincronización de personas, grupos, fotos y dispositivos se verificó contra el servidor HikCentral real. Las consultas no usan usuario Artemis (`userId`); el alta de vehículos sí lo envía.

En **Configuración > HikCentral**, un administrador puede guardar la URL HTTPS, Key (AppKey), Secret (AppSecret) y la ruta opcional del archivo CA. La Key y el Secret se guardan cifrados, nunca se recuperan en el formulario ni se incluyen en la auditoría; deje sus campos vacíos para conservarlos. El archivo CA debe ser legible por el servidor web y los workers. Vaciar esa ruta restaura los certificados de confianza del sistema, sin desactivar TLS.

Los ajustes del panel tienen prioridad y se consultan en las solicitudes de importación, también desde la cola o el comando. Si aún no se han guardado ajustes, se usan las variables del servidor:

```dotenv
HIKCENTRAL_URL=https://hikcentral.interno:443
HIKCENTRAL_KEY=
HIKCENTRAL_SECRET=
HIKCENTRAL_CA_BUNDLE=/ruta/ca-interna.pem
```

`HIKCENTRAL_URL` es el origen del servidor, **sin `/artemis`**. La aplicación agrega `/artemis/api/resource/v1/person/personList`. Usa POST JSON y firma HMAC-SHA256/Base64 con `x-ca-key`. La validación TLS permanece activa y no se siguen redirecciones.

En **Configuración > HikCentral > Sincronización de HikCentral**, marque los recursos y guarde su frecuencia individual en minutos (entre 1 y 10 080; 0 = solo manual). De forma predeterminada solo está habilitado **Personas**, en modo manual. **Sincronizar ahora** pone en cola los recursos habilitados según las preferencias guardadas. Para la ejecución automática se necesitan el scheduler y un worker de colas; el intervalo se mide entre inicios de cada recurso, aunque un intento falle. Los resultados por recurso se registran en la auditoría.

| Recurso | Qué hace |
|---|---|
| Personas | Crea o actualiza el personal. Conserva los estados locales; no confunde `personId` con `personCode`. |
| Grupos | Importa el catálogo de organizaciones y su jerarquía. Vincula a las personas ya importadas sin reemplazar grupos de interfazH ni cambiar estados de baja. |
| Tarjetas | Lee las tarjetas ligadas a cada persona en HikCentral (`person/personCode/personInfo`, sin `userId`). Registra y asigna localmente RFID decimales a personas activas ya vinculadas con HikCentral, preservando ceros iniciales. Omite conflictos y no repone asignaciones revocadas de la misma persona ni envía nada a dispositivos. |
| Eventos | Lee eventos de acceso (`/api/acs/v1/door/events`) solo de las puertas de **dispositivos agregados al sistema** y de los tipos marcados en **Tipos de evento a leer**. Los registra en Movimientos con su nombre de tipo, sin duplicados. Si tiene frecuencia automática, además se relee como respaldo a las 23:59 de cada día (desde las 00:00 del día anterior) y el sábado a las 23:59 (los últimos 7 días), en la zona horaria configurada, por si un dispositivo subió eventos tarde. |
| Fotos | Descarga retratos JPEG o PNG de hasta 5 MB de personas ya vinculadas. Los guarda en almacenamiento privado y se consultan en la columna Foto de Personal, con el permiso `people.view` y acceso a su empresa. |

En **Logs > Logs de sync de HikCentral** los administradores pueden consultar los 20 resultados registrados más recientes, con fecha, recurso, ejecución manual, automática o de respaldo, estado y conteos disponibles. Use **Actualizar historial** después de solicitar una sincronización.

La sincronización no elimina registros ausentes. Si un recurso falla, los demás recursos habilitados y pendientes siguen su curso; las filas ya guardadas no se revierten.

### Eventos de HikCentral

Cada lectura continúa desde la última con 15 minutos de traslape para no perder eventos tardíos. La primera lectura toma el último día y, tras una interrupción, se recuperan como máximo 7 días. Si no hay dispositivos agregados no se consulta nada. La persona se vincula por su ID de HikCentral y la dirección se toma de la configuración del dispositivo. La URI de la fotografía del evento no se guarda. Si HikCentral rechaza un tipo de evento (`eventType parameter error`), ese tipo se omite y el historial lo indica como **Tipos rechazados por HikCentral**; los demás se siguen leyendo.

### Lectores y sentido de paso

Un dispositivo puede tener varios lectores (por ejemplo, uno de entrada y otro de salida en la misma puerta). SmartGate los detecta automáticamente con los eventos recibidos: en HikCentral por `readerIndexCode` y `readerName` (su API no permite listarlos) y en ISAPI por `cardReaderNo`. En **Dispositivos › Lectores** se define el sentido de cada uno; al detectarse se propone a partir del nombre («Entrada», «Salida»). Si un lector queda «No determinado» se usa el sentido del dispositivo. Al cambiar el sentido de un lector se corrigen los movimientos ya registrados de ese lector. Los cambios de sentido se auditan en Auditorías › Dispositivos. En **Pareja de carril** se vinculan los dos lectores enfrentados del mismo equipo; cada lector puede pertenecer a una sola pareja.

El menú **Panel** agrupa los tableros. **Resumen** muestra los pasos del día separados en entradas y salidas de personas y vehículos, en total y por empresa del dispositivo; los dispositivos sin empresa se agrupan en «Sin empresa». También muestra las personas estimadas dentro de cada empresa, sumando sus áreas principales y subáreas sin duplicarlas, según el último paso configurado, aunque sea de otro día. Una empresa sin lectores asignados a áreas aparece como «Sin configurar»; las ubicaciones desconocidas no se cuentan. Cuenta pasos agrupados con las mismas reglas de los tableros, según la fecha y hora del movimiento representativo en la zona horaria configurada; excluye los accesos denegados y los pasos sin sentido determinado. **Eventos de personas** y **Eventos de vehículos** muestran hasta 20 movimientos resumidos con fecha y hora, credencial o tag, movimiento y punto de acceso. Sus enlaces navegan sin recargar la página y cada tabla se actualiza cada 30 segundos sin volver a cargar el resto del panel. **Dashboard por áreas** (permiso `areas.view`) muestra las personas y vehículos estimados dentro, en total, por empresa y por área principal con sus subáreas, respetando las empresas del rol; se actualiza cada 60 segundos.

Si un mismo tag se lee varias veces en el mismo acceso y no pasan más de 10 segundos entre lecturas consecutivas, el panel muestra una sola fila. El primer lector con sentido conocido y acceso válido indica «Entró» o «Salió». Si las primeras lecturas válidas de sentidos opuestos tienen la misma hora, el sentido queda «No determinado». Las lecturas sin tag no se agrupan. **Ver lecturas** muestra solo la secuencia de lecturas cercanas que forma ese paso, incluso si una lectura no tiene titular identificado. Esta regla resume lo que detectaron los lectores; no confirma por sí sola el paso físico ni cambia los registros originales.

Para vehículos, la primera lectura inicia una ventana fija de 180 segundos: las lecturas del mismo tag y vehículo en el mismo acceso o pareja de lectores dentro de esa ventana cuentan como un paso. En una pareja, el primer lector indica el sentido; si no está determinado, no se infiere del segundo. Las lecturas originales permanecen disponibles en **Ver lecturas**. Configurar o cambiar una pareja también modifica cómo se resumen los eventos históricos.

### Cámaras y fotografías de los eventos

En **Administrativos › Cámaras** se registran cámaras Axis (`/axis-cgi/jpg/image.cgi`) o Hikvision (`/ISAPI/Streaming/channels/{canal}01/picture`) con autenticación digest, y cada una se liga a una o varias puertas. Se aceptan certificados autofirmados en las cámaras. **Probar** toma una imagen en ese momento.

Los eventos sincronizados pueden llegar tarde, por lo que la foto se toma con el aviso en tiempo real de HikCentral. Un administrador debe capturar la dirección con la que HikCentral llega a SmartGate (no `localhost`; el host virtual del servidor web debe responder en esa dirección) y usar **Activar avisos en HikCentral**. SmartGate suscribe los **Tipos de evento a leer** con `eventService/v1/eventSubscriptionByEventTypes` hacia una URL secreta `/api/hikcentral/events/{token}`. HikCentral mantiene un destino por credencial de API: activar los avisos reemplaza el de otro sistema que use la misma Key para esos eventos. Vuelva a activarlos si cambia los tipos de evento o la dirección.

La fotografía se guarda en el almacenamiento privado y se une al movimiento cuando la sincronización de **Eventos** lo registra. Se muestra en los tableros de eventos, en **Ver lecturas** y en Movimientos. No hay foto si el aviso no llega, llega más de 30 segundos después de la lectura (revise la hora de los equipos) o la cámara falla. Las fotos se conservan siempre y se incluyen en los respaldos: vigile el espacio en disco.

### Dispositivos de HikCentral

La sincronización de **Dispositivos** (`acsDevice/acsDeviceList`) solo actualiza un catálogo; no registra equipos en el sistema. En **Dispositivos › Disponibles en HikCentral** un administrador agrega manualmente cada equipo y después captura su URL ISAPI, credenciales y ubicación. Cada dispositivo pertenece a una empresa: si solo existe una se asigna automáticamente (también a los equipos que envía interfazH); si hay dos o más se debe elegir al agregarlo o guardarlo; sin empresas queda «Sin empresa». Al eliminar una empresa sus dispositivos quedan sin empresa. Las sincronizaciones posteriores actualizan IP, puerto, serie y estado de los equipos agregados, pero conservan su nombre y configuración local. Los equipos pendientes que desaparecen de HikCentral se retiran del catálogo. **Eliminar** quita un dispositivo de SmartGate (se audita como baja) y, si sigue en HikCentral, vuelve a la lista de disponibles; solo se permite cuando no tiene movimientos ni envíos de RFID registrados, para conservar la evidencia.

También puede importar solo personas, cuando están habilitadas, sin cola:

```bash
php artisan smartgate:import-people
```

Las listas de Artemis esperan `code: "0"` y `data: { total, list }`. El detalle por código de persona obtiene `cards[].cardNo`; las fotos se solicitan al mismo servidor Artemis con `personId` y `picUri`, sin seguir la URI como URL.

En **Empresas**, un administrador puede asociar varios grupos vigentes de HikCentral a una empresa; cada grupo solo puede asociarse a una empresa. Las personas de los grupos seleccionados (no sus subgrupos, salvo que también se seleccionen) se asignan a esa empresa, incluso si tenían otra; se actualizan de inmediato las personas cuyo grupo de HikCentral ya se conoce y, posteriormente, mediante las sincronizaciones de **Personas** o **Grupos**. Al salir del grupo o quitar la asociación se elimina la empresa asignada automáticamente, salvo que el nuevo grupo esté vinculado a otra empresa. Mientras esté vigente la asociación no puede cambiarse manualmente la empresa de esas personas. Sincronice primero los grupos y las personas de HikCentral.

El selector de empresas oculta los grupos configurados para vehículos y bajas, sin modificar asociaciones existentes. Sus subgrupos siguen disponibles por separado.

Si las solicitudes permanecen en cola sin resultados, confirme que esté activo el worker de **SmartGate**, no solo el de otra aplicación. Si el historial indica un error de certificado, instale en HikCentral un certificado cuyo SAN coincida con el host de la URL. Para una CA interna, guarde su cadena PEM de confianza en el campo **Archivo de certificados CA**. La copia del certificado no sustituye la comprobación del nombre del host.

HikCentral suele presentar un certificado autofirmado emitido para `127.0.0.1`. En lugar de desactivar la verificación como TGuard, use **Obtener huella** y guarde la configuración: SmartGate fija la llave pública (`sha256//...`, también `HIKCENTRAL_TLS_PIN`) y aborta antes de enviar la solicitud firmada si el servidor presenta otra llave. Si HikCentral renueva su certificado, vuelva a obtener la huella.

### Grupo de vehículos

Al sincronizar **Personas** o **Grupos**, los registros de HikCentral en el grupo de vehículos y sus subgrupos se incorporan al catálogo de vehículos. Si HikCentral devuelve nombre y apellido separados, se usan como placa y modelo; de lo contrario se usa el nombre completo como placa y se deja el modelo vacío. La placa se normaliza a mayúsculas. Se vinculan por ID de HikCentral y no se sobrescriben los datos de vehículos existentes. Una placa ya vinculada a otro ID detiene la sincronización para resolver el conflicto. Los vehículos importados quedan sin clasificar y sin empresa: solo Administrador puede verlos hasta que complete su clasificación y empresa o responsable. Sus RFID se procesan por separado en la sincronización de Tarjetas.

Al crear un vehículo en SmartGate (personal o de empresa), se registra como persona mediante `/api/resource/v1/person/single/add`: la placa normalizada se envía como `personCode` y `personGivenName`, el modelo como `personFamilyName` y el grupo configurado como `orgIndexCode`. Es obligatorio seleccionar un RFID existente y disponible; su número se envía como `cards: [{"cardNo": "..."}]`, conservando ceros iniciales. Configure también **Usuario de HikCentral (userId)** en la misma pantalla (o `HIKCENTRAL_USER_ID` cuando no hay configuración guardada). No se envían fotografías ni huellas. La vigencia empieza al crear el registro y termina diez años después.

En el selector se muestra junto al número el nombre del registro de persona o vehículo vinculado en HikCentral, cuando está disponible. Este nombre se obtiene y actualiza al sincronizar **Tarjetas**; los RFID sin nombre sincronizado muestran solo el número.

El RFID debe pertenecer a una empresa autorizada, no estar inactivo, asignado ni reservado para otro vehículo; en vehículos de empresa debe ser de esa misma empresa o no tener empresa. Al confirmar el alta queda reservado mediante `vehicles.hikcentral_rfid_tag_id`, para impedir enviarlo o asignarlo a otro titular. Esta reserva no sustituye la asignación local: desde **Asignaciones RFID** se puede asignar al mismo vehículo, con persona responsable si es personal, conservando las reglas existentes.

En **RFID**, el catálogo muestra la placa del vehículo de una asignación activa o una reserva de HikCentral, siempre que el usuario tenga acceso a ese vehículo. Si no hay vehículo asignado, la celda queda vacía.

La vista **RFID > Vehículos** muestra también el número económico y las personas vinculadas al vehículo mediante asignaciones RFID vigentes y visibles para el usuario.

El alta es síncrona: sin grupo vigente, usuario, conexión o respuesta válida con ID, el vehículo no se guarda en SmartGate y el formulario muestra el error. El ID confirmado se conserva en `vehicles.hikcentral_person_id`. Antes de crear se consulta el catálogo remoto por placa: un registro con la misma placa, nombre, modelo y grupo se reutiliza, para poder reintentar después de una respuesta perdida sin duplicarlo; su detalle debe confirmar también el RFID seleccionado. Si los datos o el RFID no coinciden se bloquea el alta. Una falla de conexión puede dejar el registro creado en HikCentral aunque SmartGate no haya recibido confirmación. Editar vehículos existentes no crea ni modifica personas ni cambia su RFID en HikCentral.

**Eliminados en HikCentral.** Si un grupo ya no aparece en el catálogo de HikCentral, la sincronización de Grupos lo pasa a inactivo (se oculta de Grupos y de los selectores y se lista en Inactivos › Grupos inactivos). Si una tarjeta leída antes de HikCentral ya no está ligada a ninguna persona allí, la sincronización de Tarjetas revoca su asignación vigente (solicitando la baja en los dispositivos), marca el RFID como inactivo y lo lista en Inactivos › RFID inactivos; un RFID inactivo no puede asignarse. Ambos se reactivan automáticamente si vuelven a aparecer. Para detectar bajas, Tarjetas también consulta a las personas inactivas, sin asignarles nada; los RFID registrados manualmente que nunca se vieron en HikCentral no se tocan.

En **Configuración > HikCentral > Grupo de vehículos**, elija el grupo de HikCentral cuyos registros representan vehículos. Esas "personas" (y las de sus subgrupos) quedan inactivas y no se listan en Personal. En la sincronización de **Tarjetas**, sus tarjetas se registran en el catálogo RFID marcadas **Para vehículos**; si el nombre o el código del registro coincide con la placa de un vehículo **de la empresa** activo, el tag se le asigna automáticamente (sin reponer asignaciones revocadas de ese vehículo y sin enviar nada a dispositivos). Un tag de vehículo solo puede asignarse a un vehículo, solo o junto con su persona responsable. La clasificación también aplica a los tags creados en SmartGate que existan en HikCentral: si quien tiene la tarjeta está fuera del grupo de vehículos, el tag deja de estar marcado **Para vehículos**, sin modificar asignaciones existentes. Sin grupo de vehículos configurado no se cambia la marca. No puede ser el mismo grupo que el de bajas.

### Grupo de bajas

En **Configuración > HikCentral > Grupo de bajas**, elija un grupo sincronizado de HikCentral. Al guardar y en cada sincronización de grupos, las personas de ese grupo o de sus subgrupos quedan inactivas en SmartGate, sus RFID activos se revocan y se solicita su baja en los equipos donde se habían enviado. Si una persona sale del grupo, se reactiva, pero sus tarjetas no se reasignan automáticamente.

## Recepción de datos de interfazH

SmartGate expone una API para recibir los recursos que envía interfazH. En SmartGate, abra **Configuración > API interfazH** y genere un token; cópielo en ese momento y configúrelo como token de conexión SmartGate en interfazH. SmartGate almacena únicamente el hash, por lo que no se puede volver a consultar: genere uno nuevo para rotarlo. Puede revocarlo desde la misma pantalla. Use HTTPS fuera del entorno local y mantenga el secreto fuera del repositorio. Si no hay un token activo, la API responde `503`.

| Método y ruta | Función |
|---|---|
| `POST /api/connection` | Verifica la conexión y el token |
| `POST /api/devices` | Recibe dispositivos |
| `POST /api/doors` | Recibe puertas |
| `POST /api/groups` | Recibe grupos |
| `POST /api/personnel` | Recibe personal |
| `POST /api/events` | Recibe eventos |

Las rutas de recursos aceptan JSON con `source` y un arreglo `data` de hasta 100 registros, cada uno con un `id`:

```json
{"source":"attendance","data":[{"id":1,"personCode":"00123","complete_name":"Ejemplo"}]}
```

Para `personnel`, cada registro debe incluir también `personCode` (texto) y `complete_name`. SmartGate usa `personCode` como `employee_number`, conservando ceros iniciales, y `complete_name` como nombre. El `id` numérico se conserva únicamente como identificador externo del registro. Si el número de empleado ya existe, solo se actualiza el nombre; se conservan el departamento, el vínculo con HikCentral, el estado y las asignaciones locales. Una persona nueva queda activa, sin inventar departamento ni `hikcentral_id`. Esta importación ocurre en la misma transacción que la recepción: si un registro no es válido, no se acepta parcialmente el lote.

Para `groups`, cada registro requiere `name` y acepta `parent_id` opcional. Se guardan en la tabla `groups` (identificados por `source` + `external_id`, el `id` de interfazH) conservando la jerarquía. El `group_id` opcional de `personnel` enlaza la persona mediante `people.group_id`; enviar `null` la desvincula. Si una persona o un subgrupo llega antes que su grupo, se crea un grupo provisional `Grupo {id}` que se completa al recibir el grupo.

Las personas cuyo grupo se llama `BAJA` o `BAJAS` (sin distinguir mayúsculas) se inactivan y se revocan sus RFID activos. Si después interfazH las mueve a otro grupo, se reactivan; una persona inactivada manualmente fuera de bajas no se reactiva. Si un grupo se renombra a `BAJAS`, se inactivan todas sus personas.

Para `devices`, cada registro requiere `name` y acepta `ip_address`, `port`, `code` (serie), `type` y `status` (`1` = en línea). Se guardan en `devices` identificados por `source` + `external_id`; el modelo se deduce de la serie (por ejemplo `DS-K1T341CMFW`). Las sincronizaciones posteriores solo actualizan nombre, IP, puerto, serie, tipo y estado: la URL ISAPI, las credenciales, la ubicación, el sentido y la habilitación de lectura/escritura se configuran en SmartGate y nunca se sobrescriben. Un equipo importado queda sin lectura ni escritura hasta capturar su URL ISAPI, usuario y contraseña.

Envíe `Authorization: Bearer <token>` y `Content-Type: application/json`. Una recepción correcta responde `{"success":true,"accepted":1}`; la ruta de conexión responde `{"success":true}`. Los registros se guardan en `integration_records`, identificados por origen, recurso e ID externo: volver a enviar un lote actualiza los registros existentes sin duplicarlos. Además del payload original, el personal se importa al catálogo local; los demás recursos siguen disponibles en la bandeja de integraciones y no configuran permisos ni equipos.

## Dispositivos Hikvision y límites de compatibilidad

Modelos informados: DS-K1T671TM-3XF, DS-K1T342MFWX-E1, DS-K1T341CMFW y DS-K280120220621V. **La compatibilidad depende del firmware y de las capacidades reales; ninguno fue validado físicamente durante el desarrollo.** El identificador DS-K280120220621V podría incluir un número de serie: confirme modelo/firmware. Los controladores DS-K2801 pueden requerir SDK u otro protocolo y no deben asumirse compatibles con ISAPI.

Registre el dispositivo con su URL base, credenciales y ubicación. Las contraseñas se cifran con `APP_KEY` y no se incluyen en la bitácora. Use una cuenta técnica de mínimos privilegios y una red de administración restringida. Se permite HTTP para hardware legado, pero se recomienda HTTPS con `HIKVISION_CA_BUNDLE`.

Lectura y escritura están **deshabilitadas por defecto**. Antes de habilitarlas:

1. Consulte capacidades y firmware en un equipo de ensayo.
2. Confirme autenticación HTTP Digest y las rutas/contratos de `config/hikvision.php`.
3. Compruebe un evento conocido y el formato de tarjeta decimal, incluidos ceros iniciales. No hay conversión automática desde UID hexadecimal ni entre tecnologías RFID.
4. Verifique que el número de empleado de SmartGate coincide exactamente con `employeeNo` del equipo.
5. Pruebe alta, lectura, revocación y confirmación remota. No valide contra un punto de acceso crítico en operación.

El adaptador consulta:

- `POST /ISAPI/AccessControl/AcsEvent?format=json`: eventos de acceso, `major=5`, todos los subtipos.
- `POST /ISAPI/AccessControl/UserInfo/Search?format=json`: verifica el empleado existente.
- `POST /ISAPI/AccessControl/CardInfo/Search?format=json`: verifica la titularidad remota antes de modificar o revocar.
- `PUT /ISAPI/AccessControl/CardInfo/SetUp?format=json`: vincula la tarjeta.
- `PUT /ISAPI/AccessControl/CardInfo/Delete?format=json`: revoca la tarjeta.

**No crea usuarios en los equipos ni modifica planes, vigencias, permisos de puerta o apertura.** Distribuya primero el personal y sus permisos desde HikCentral. Si el empleado no existe en el equipo, el envío falla explícitamente. Esto evita sobrescribir la configuración de acceso existente.

Si la tarjeta ya pertenece a otro empleado en el equipo, SmartGate detiene tanto el alta como la baja. Concilie esa diferencia manualmente antes de reintentar. Una baja de una tarjeta verificada como ausente es idempotente.

Las asignaciones locales pueden guardarse sin equipos seleccionados; no equivalen a tarjetas instaladas. Para enviarlas seleccione equipos habilitados al asignar. Una revocación solicita la baja en todos los equipos registrados en esa asignación. No se permite reutilizar el RFID mientras quede alguna baja sin confirmar. Si un equipo está fuera de línea, **la tarjeta puede seguir activa físicamente** hasta confirmar la revocación.

La primera lectura recupera aproximadamente las últimas 24 horas; las siguientes incluyen un solapamiento de 5 minutos. La retención del equipo, los reinicios y las interrupciones prolongadas pueden causar pérdida de eventos que ya no estén disponibles. No hay recuperación histórica ilimitada ni conexión mediante SDK en esta versión.

## Interpretación de movimientos

- Todas las fechas, filtros y tareas programadas usan **UTC**. Configure NTP en servidores y equipos.
- La atribución RFID usa la asignación vigente en la fecha del evento, no el propietario actual. Los eventos recibidos antes de registrar la asignación permanecen sin atribuir; no se reescribe evidencia automáticamente.
- Un vehículo se identifica por la asociación histórica del RFID, no mediante lectura de placa ni detección física independiente.
- `major:minor` conserva el código del equipo. Un evento rechazado no es un paso confirmado. El sentido entrada/salida corresponde a la configuración del punto, no se infiere del código.
- Las tarjetas desconocidas no se atribuyen al empleado actual como alternativa. No hay seguimiento GPS ni ubicación fuera de los puntos de lectura.
- CSV incluye el día final completo y neutraliza fórmulas de hoja de cálculo. Importe las columnas RFID/empleado como texto para no perder ceros iniciales.

## Roles y auditoría

| Rol | Acceso |
|---|---|
| Administrador | Todos los módulos, usuarios, integraciones y respaldos |
| Operador | Personal, vehículos, RFID y consulta de movimientos |
| Auditor | Consulta de movimientos, exportación y bitácora |

Los permisos se verifican en el servidor para cada acción, no solamente al ocultar botones. Cada acción concede también la consulta de su módulo, sin conceder otras acciones; la exportación concede consulta de movimientos. Crear, editar, desactivar, reactivar y eliminar son permisos independientes cuando esas acciones existen. RFID separa registro, asignación, revocación y reintentos; dispositivos separa lectura de eventos y activación de lectura/escritura; respaldos separa creación, descarga, subida y restauración. La eliminación de vehículos revoca sus asignaciones como parte de la operación. No hay borrado de personas, asignaciones ni movimientos desde la interfaz.

La migración convierte los permisos `*.manage` existentes en los permisos específicos equivalentes, tanto para roles como para permisos directos de usuarios. Las restricciones por empresa y las funciones exclusivas de Administrador se conservan. Para configurar HikCentral se requieren `integrations.configure` y `settings.integration`; para sincronizar manualmente, `integrations.sync`. La migración no puede revertirse automáticamente sin perder cambios posteriores en permisos: restaure el respaldo anterior si necesita regresar a la versión previa.

La bitácora conserva actor, fecha, origen, IP y cambios, excluyendo contraseñas. Las solicitudes web se vinculan con su actor y entidad; los trabajos ejecutados por cola se registran como sistema.

La base de datos **no es un almacén criptográficamente inmutable**: un administrador de base de datos puede alterarla. Para requisitos regulatorios configure exportación externa WORM/solo anexado, políticas de conservación, monitoreo, privilegios separados y pruebas de restauración. Limite acceso a datos personales, documente la finalidad y defina retención según su normativa. No se incluye eliminación automática de evidencia.

## Temas de la interfaz

El encabezado permite elegir **Auto**, **Día** o **Noche**. Auto usa el tema de día de 07:00 a 19:00 según la zona horaria configurada y el de noche el resto. La elección se guarda en cada navegador. Los colores de ambos temas son las variables al inicio de `resources/css/app.css`.

## Configuración

El bloque **Configuración** del menú es exclusivo de Administrador y exige los permisos específicos del módulo. Agrupa:

- **Respaldos**.
- **Correo SMTP**: servidor, puerto, seguridad (`smtp` = STARTTLS/sin cifrado, `smtps` = SSL/TLS implícito), usuario, contraseña (cifrada con `APP_KEY`, nunca se muestra ni se audita) y remitente. Incluye envío de un correo de prueba. Mientras no se configure se usa `MAIL_*` del `.env`.
- **Zona horaria**: los registros se guardan siempre en UTC; la zona configurada se usa para mostrar fechas, filtrar movimientos por día, exportar el CSV y programar tareas (respaldos a las 02:00 de esa zona).

Los ajustes se guardan en la tabla `settings`. Al guardarlos se envía la señal de `queue:restart` para que los workers carguen la nueva configuración.

## Respaldos y restauración

`BACKUP_ARCHIVE_PASSWORD` es opcional:

```dotenv
# Opcional: cifra los archivos ZIP si se configura
BACKUP_ARCHIVE_PASSWORD=
BACKUP_NOTIFICATION_EMAIL=operaciones@su-dominio.com
```

Se pueden generar respaldos sin `BACKUP_ARCHIVE_PASSWORD` ni `APP_KEY`. Si se configura `BACKUP_ARCHIVE_PASSWORD`, los ZIP se cifran y se necesitará la misma contraseña para validarlos y restaurarlos; si se deja vacío, se generan sin cifrar. Como contienen la base de datos y archivos privados, protege los ZIP sin cifrar y no los publiques. La generación del respaldo no usa `APP_KEY`; la aplicación sí lo necesita para sus funciones de cifrado y para descifrar después las credenciales de dispositivos guardadas en la base.

La pantalla **Respaldos**, disponible para administradores, encola respaldos y permite descargar los ZIP guardados en el disco privado `backups` (`storage/app/backups`). También permite subir un ZIP de hasta 1 GiB; valida la contraseña solo si el archivo está cifrado. Los respaldos incluyen la base de datos y `storage/app/private`, pero no `.env`, código, dependencias ni repositorio Git. Los archivos no son accesibles mediante `storage:link`.

Para trasladar datos a otro servidor, descargue el ZIP desde **Respaldos** en el servidor de origen. En el destino, suba el ZIP y, tras validarse, restaure el archivo de la lista escribiendo `RESTAURAR`. Para ZIP cifrados configure la misma `BACKUP_ARCHIVE_PASSWORD`; para recuperar las credenciales cifradas de dispositivos, conserve y configure el `APP_KEY` original. La restauración se ejecuta en cola: primero crea un respaldo de seguridad y después reemplaza la base de datos y los archivos privados. Requiere el worker activo y que la base de datos use MySQL/MariaDB o SQLite. Puede cerrar la sesión actual; verifique también la versión de la aplicación antes de restaurar. El servidor web debe aceptar cargas de hasta 1 GiB (`upload_max_filesize`, `post_max_size` y, si aplica, `client_max_body_size`).

La programación es: respaldo 02:00, limpieza Spatie 03:00 y monitoreo 04:00 UTC. Ajuste retención en `config/backup.php`. Configure transporte de correo real; el mailer `log` de desarrollo no envía alertas.

**Antes de producción añada un destino externo** a Filesystem y a los discos de Backup/Monitor, con el driver correspondiente. El disco local no protege ante pérdida del servidor. Guarde `APP_KEY`, las variables de integración y la contraseña del ZIP en un gestor de secretos separado: sin `APP_KEY` no se recuperan las credenciales cifradas de dispositivos.

Si la aplicación no está disponible o se necesita una recuperación controlada:

1. Pruebe primero en un entorno aislado sin conectividad a los equipos.
2. Detenga workers y scheduler, y ponga la aplicación en mantenimiento.
3. Recupere y descifre un ZIP verificado con una herramienta compatible con AES; restaure su dump en una base vacía y sus archivos privados.
4. Restaure la configuración segura y el `APP_KEY` original; despliegue la misma revisión del código y sus dependencias.
5. Valide usuarios, asignaciones, bitácora y fechas. No reproduzca trabajos RFID antiguos sin conciliarlos con el estado físico de los equipos.
6. Reactive workers/scheduler solo después de reconciliar los accesos. Documente la restauración en la bitácora operativa.

## Pruebas

```bash
php artisan test
vendor/bin/pint --test
npm run build
```

PHPUnit usa SQLite en memoria por defecto (requiere PDO SQLite). También puede usar **una base MySQL/MariaDB desechable y exclusiva de pruebas**:

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_DATABASE=smartgate_test \
DB_USERNAME=smartgate_test DB_PASSWORD=su_clave vendor/bin/phpunit
```

Nunca ejecute las pruebas contra una base compartida o de producción: `RefreshDatabase` ejecuta migraciones y puede reconstruir tablas. Las pruebas de integración usan respuestas simuladas para HikCentral e ISAPI, incluido el desafío Digest; no sustituyen la validación con hardware.
