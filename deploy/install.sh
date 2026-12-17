#!/usr/bin/env bash
# Instalador de SmartGate para Ubuntu/Debian con Apache, MySQL y Supervisor.
# Instala desde cero o actualiza una instalación existente con --update.
set -Eeuo pipefail

usage() {
    cat <<'EOF'
Uso: sudo deploy/install.sh [opciones]
     sudo deploy/install.sh --update --backup-confirmed [--dir RUTA] [--web-user USUARIO] [--name NOMBRE] [--skip-supervisor]
     sudo deploy/install.sh --create-admin --admin-email CORREO [--admin-name NOMBRE] [--dir RUTA] [--web-user USUARIO]

  --update                Actualizar desde el código ya desplegado, sin editar .env, Apache ni Supervisor
  --create-admin          Crear solo la primera cuenta administrativa en una aplicación ya instalada
  --backup-confirmed      Confirma que existe un respaldo previo de la base, .env, storage y versión anterior
  --dir RUTA              Directorio de la aplicación (predeterminado: el del repositorio de este script)
  --repo URL              Clonar el repositorio en --dir si todavía no existe
  --branch RAMA           Rama a clonar (predeterminado: main)
  --name NOMBRE           Prefijo del sitio Apache y de los programas Supervisor (predeterminado: smartgate)
  --domain DOMINIO        ServerName de Apache (predeterminado: smartgate.localhost)
  --https                 APP_URL con https:// y cookies seguras (configure el certificado, p. ej. certbot --apache)
  --web-user USUARIO      Usuario de Apache, worker y scheduler (predeterminado: www-data)
  --db-host HOST          (predeterminado: 127.0.0.1)
  --db-port PUERTO        (predeterminado: 3306)
  --db-name NOMBRE        (predeterminado: smartgate)
  --db-user USUARIO       (predeterminado: smartgate)
  --db-password CLAVE     Si se omite, se conserva la de .env o se genera una al usar --create-db
  --create-db             Crear base de datos y usuario MySQL locales (usa la cuenta root por socket)
  --admin-email CORREO    Crear el administrador inicial (pide la contraseña de forma interactiva)
  --admin-name NOMBRE     (predeterminado: Administrador)
  --install-packages      Instalar Apache, PHP, MySQL, Supervisor, Composer y Node con apt
  --skip-apache           No configurar Apache
  --skip-supervisor       No configurar worker ni scheduler
  -h, --help              Mostrar esta ayuda
EOF
}

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO=""
BRANCH="main"
NAME="smartgate"
DOMAIN="smartgate.localhost"
HTTPS=0
WEB_USER="www-data"
DB_HOST="127.0.0.1"
DB_PORT="3306"
DB_NAME="smartgate"
DB_USER="smartgate"
DB_PASSWORD=""
CREATE_DB=0
ADMIN_EMAIL=""
ADMIN_NAME="Administrador"
INSTALL_PACKAGES=0
SKIP_APACHE=0
SKIP_SUPERVISOR=0
UPDATE=0
CREATE_ADMIN=0
BACKUP_CONFIRMED=0
INSTALL_OPTIONS=()

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo|--branch|--domain|--https|--db-*|--create-db|--admin-*|--install-packages|--skip-apache)
            INSTALL_OPTIONS+=("$1") ;;
    esac
    case "$1" in
        --update) UPDATE=1; shift ;;
        --create-admin) CREATE_ADMIN=1; shift ;;
        --backup-confirmed) BACKUP_CONFIRMED=1; shift ;;
        --dir) DIR="$2"; shift 2 ;;
        --repo) REPO="$2"; shift 2 ;;
        --branch) BRANCH="$2"; shift 2 ;;
        --name) NAME="$2"; shift 2 ;;
        --domain) DOMAIN="$2"; shift 2 ;;
        --https) HTTPS=1; shift ;;
        --web-user) WEB_USER="$2"; shift 2 ;;
        --db-host) DB_HOST="$2"; shift 2 ;;
        --db-port) DB_PORT="$2"; shift 2 ;;
        --db-name) DB_NAME="$2"; shift 2 ;;
        --db-user) DB_USER="$2"; shift 2 ;;
        --db-password) DB_PASSWORD="$2"; shift 2 ;;
        --create-db) CREATE_DB=1; shift ;;
        --admin-email) ADMIN_EMAIL="$2"; shift 2 ;;
        --admin-name) ADMIN_NAME="$2"; shift 2 ;;
        --install-packages) INSTALL_PACKAGES=1; shift ;;
        --skip-apache) SKIP_APACHE=1; shift ;;
        --skip-supervisor) SKIP_SUPERVISOR=1; shift ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Opción desconocida: $1" >&2; usage >&2; exit 2 ;;
    esac
done

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33mAviso:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[1;31mError:\033[0m %s\n' "$*" >&2; exit 1; }
artisan() { runuser -u "$WEB_USER" -- php "$DIR/artisan" "$@"; }

[[ $EUID -eq 0 ]] || die "Ejecute el instalador con sudo."
if [[ $CREATE_ADMIN -eq 1 ]]; then
    [[ $UPDATE -eq 0 && $BACKUP_CONFIRMED -eq 0 ]] || die "--create-admin no se combina con --update ni --backup-confirmed."
    for option in "${INSTALL_OPTIONS[@]}"; do
        case "$option" in
            --admin-email|--admin-name) ;;
            *) die "--create-admin no admite la opción de instalación $option." ;;
        esac
    done
    [[ -n "$ADMIN_EMAIL" ]] || die "Indique --admin-email para la primera cuenta."
    [[ -f "$DIR/artisan" && -s "$DIR/.env" && -r "$DIR/vendor/autoload.php" ]] ||
        die "No se encontró una aplicación instalada con .env y dependencias en $DIR."
    [[ -t 0 ]] || die "--create-admin requiere una terminal interactiva para solicitar la contraseña."
    id "$WEB_USER" >/dev/null 2>&1 || die "No existe el usuario $WEB_USER."
    command -v php >/dev/null || die "Falta PHP."
    DIR="$(cd "$DIR" && pwd)"
    cd "$DIR"
    step "Creando la cuenta administrativa inicial"
    artisan smartgate:admin "$ADMIN_EMAIL" --name="$ADMIN_NAME"
    exit 0
fi
[[ "$NAME" =~ ^[a-z0-9][a-z0-9-]*$ ]] || die "--name solo admite minúsculas, dígitos y guiones."
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || die "--domain no es válido."
[[ "$DB_PASSWORD" != *[\'\"\\\$\`[:space:]]* ]] || die "--db-password no puede contener comillas, \\, \$, \` ni espacios."
[[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$DB_USER" =~ ^[A-Za-z0-9_]+$ ]] || die "--db-name y --db-user solo admiten letras, dígitos y guiones bajos."

if [[ $UPDATE -eq 1 ]]; then
    [[ ${#INSTALL_OPTIONS[@]} -eq 0 ]] || die "Opciones solo para instalación inicial: ${INSTALL_OPTIONS[*]}."
    [[ $BACKUP_CONFIRMED -eq 1 ]] || die "Haga un respaldo verificable antes de actualizar y confirme con --backup-confirmed."
    [[ -f "$DIR/artisan" && -s "$DIR/.env" ]] || die "No se encontró una instalación existente con .env en $DIR."
else
    [[ $BACKUP_CONFIRMED -eq 0 ]] || die "--backup-confirmed se usa con --update."
    [[ ! -e "$DIR/.env" ]] || die "Ya existe .env en $DIR. Para actualizar utilice --update; no se sobrescribirá su configuración."
fi

random_secret() {
    local secret
    secret="$(openssl rand -base64 96 | tr -dc 'A-Za-z0-9')"
    printf '%s' "${secret:0:${1:-32}}"
}

if [[ $INSTALL_PACKAGES -eq 1 ]]; then
    step "Instalando paquetes del sistema"
    export DEBIAN_FRONTEND=noninteractive
    apt-get update
    apt-get install -y git curl unzip openssl acl apache2 libapache2-mod-php mysql-server mysql-client supervisor \
        php-cli php-mysql php-curl php-mbstring php-xml php-zip php-bcmath php-intl php-gd composer nodejs npm
fi

# --- Código fuente ---------------------------------------------------------
if [[ ! -f "$DIR/artisan" ]]; then
    [[ -n "$REPO" ]] || die "No se encontró SmartGate en $DIR. Indique --repo para clonarlo."
    step "Clonando $REPO ($BRANCH) en $DIR"
    git clone --branch "$BRANCH" "$REPO" "$DIR"
fi
DIR="$(cd "$DIR" && pwd)"
cd "$DIR"
# Code is owned by its deploying user; only storage/ and bootstrap/cache/ belong to the web user.
CODE_OWNER="$(stat -c %U "$DIR")"
id "$WEB_USER" >/dev/null 2>&1 || die "No existe el usuario $WEB_USER."
WEB_GROUP="$(id -gn "$WEB_USER")"

as_owner() {
    if [[ "$CODE_OWNER" == root ]]; then
        env COMPOSER_ALLOW_SUPERUSER=1 "$@"
    else
        runuser -u "$CODE_OWNER" -- env HOME="$(getent passwd "$CODE_OWNER" | cut -d: -f6)" "$@"
    fi
}

# --- Requisitos ------------------------------------------------------------
step "Verificando requisitos"
command -v php >/dev/null || die "Falta PHP 8.4 o superior."
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || die "Se requiere PHP 8.4 o superior (instalado: $(php -r 'echo PHP_VERSION;'))."
missing=()
for ext in pdo_mysql curl mbstring xml dom zip fileinfo openssl tokenizer ctype bcmath intl gd; do
    php -m | grep -qix "$ext" || missing+=("$ext")
done
[[ ${#missing[@]} -eq 0 ]] || die "Faltan extensiones de PHP: ${missing[*]}"
command -v composer >/dev/null || die "Falta Composer 2."
command -v node >/dev/null && command -v npm >/dev/null || die "Faltan Node.js y npm."
node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit((a===20&&b>=19)||a>22||(a===22&&b>=12)?0:1)' \
    || die "Vite requiere Node.js 20.19+ de la rama 20 o Node.js 22.12+ (instalado: $(node -v))."
command -v mysqldump >/dev/null || die "Falta mysqldump (paquete mysql-client); se necesita para los respaldos."
[[ $UPDATE -eq 1 || $SKIP_APACHE -eq 1 ]] || command -v a2ensite >/dev/null || die "Falta Apache 2 (o use --skip-apache)."
[[ $SKIP_SUPERVISOR -eq 1 ]] || command -v supervisorctl >/dev/null || die "Falta Supervisor (o use --skip-supervisor)."
[[ -s composer.lock && -s package-lock.json ]] || die "Faltan composer.lock o package-lock.json; despliegue una copia completa de esta versión."
[[ ! -e public/hot ]] || die "Existe public/hot. Detenga Vite de desarrollo y quite el marcador antes de desplegar."
as_owner composer check-platform-reqs --lock --no-dev || die "El PHP de consola no cumple los requisitos de composer.lock."

build_assets() {
    step "Compilando la interfaz"
    as_owner npm ci --include=dev --no-audit --no-fund
    as_owner npm run build
    runuser -u "$WEB_USER" -- test -r public/build/manifest.json ||
        die "El usuario web no puede leer public/build/manifest.json."
}

clear_artisan_caches() {
    # No ejecutar optimize:clear: también vacía el almacén de caché de la aplicación.
    local command
    for command in config:clear route:clear view:clear event:clear; do
        artisan "$command" >/dev/null
    done
}

clear_bootstrap_manifests() {
    # Artisan cannot boot if a cached manifest names a provider Composer has removed.
    runuser -u "$WEB_USER" -- php <<'PHP'
<?php
require 'vendor/autoload.php';
Dotenv\Dotenv::create(Illuminate\Support\Env::getRepository(), getcwd())->safeLoad();
$app = new Illuminate\Foundation\Application(getcwd());
foreach ([$app->getCachedConfigPath(), $app->getCachedPackagesPath(), $app->getCachedServicesPath()] as $path) {
    if ((is_file($path) || is_link($path)) && !unlink($path)) {
        exit(1);
    }
}
PHP
}

prepare_bootstrap_cache() {
    local cache="$DIR/bootstrap/cache"
    [[ ! -L "$DIR/bootstrap" && ! -L "$cache" ]] || die "bootstrap/cache debe estar dentro de la instalación, sin enlaces simbólicos."
    step "Preparando permisos de bootstrap/cache"
    install -d -o "$WEB_USER" -g "$WEB_GROUP" -m 2770 "$cache"
    find "$cache" -maxdepth 1 -type f -name '*.php' -exec chown "$WEB_USER:$WEB_GROUP" {} + -exec chmod 660 {} +
    if [[ "$CODE_OWNER" != root && "$CODE_OWNER" != "$WEB_USER" ]] && command -v setfacl >/dev/null; then
        setfacl -m "u:$CODE_OWNER:rwx,d:u:$CODE_OWNER:rwx" "$cache"
        find "$cache" -maxdepth 1 -type f -name '*.php' -exec setfacl -m "u:$CODE_OWNER:rw" {} +
    fi
    runuser -u "$WEB_USER" -- test -w "$cache" && runuser -u "$WEB_USER" -- test -x "$cache" ||
        die "$WEB_USER no puede escribir en bootstrap/cache. Revise también los permisos de sus directorios superiores."
}

install_php_dependencies() {
    step "Instalando dependencias de PHP"
    # Composer escribe vendor como dueño del código; Artisan genera las cachés como usuario web.
    as_owner composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts
    clear_bootstrap_manifests
    clear_artisan_caches
    artisan package:discover
}

if [[ $UPDATE -eq 1 ]]; then
    command -v flock >/dev/null || die "Falta flock (paquete util-linux)."
    exec 9<"$DIR"
    flock -n 9 || die "Ya hay una actualización en curso en $DIR."
    runuser -u "$WEB_USER" -- test -r .env || die "$WEB_USER no puede leer el .env existente."
    runuser -u "$WEB_USER" -- test -w storage/framework || die "$WEB_USER no puede escribir en storage/framework."
    [[ -r vendor/autoload.php ]] || die "No existe vendor/autoload.php de la instalación anterior. Conserve vendor al desplegar el código."

    processes=("$NAME-scheduler" "$NAME-worker")
    supervisor_state() {
        local status=0 output
        output="$(supervisorctl status "$1")" || status=$?
        if [[ $status -ne 0 && $status -ne 3 ]]; then
            printf '%s\n' "$output" >&2
            return 1
        fi
        case "$output" in
            "$1"[[:space:]]*) awk 'NR == 1 {print $2}' <<<"$output" ;;
            *) printf '%s\n' "$output" >&2; return 1 ;;
        esac
    }

    if [[ $SKIP_SUPERVISOR -eq 0 ]]; then
        for process in "${processes[@]}"; do
            supervisor_state "$process" >/dev/null ||
                die "No se encontró $process en Supervisor. Revise --name o gestione los procesos externamente."
        done
    fi

    prepare_bootstrap_cache
    step "Activando mantenimiento"
    clear_bootstrap_manifests
    artisan down
    update_complete=0
    trap 'if [[ $update_complete -eq 0 ]]; then warn "Actualización incompleta. No se desactivó el mantenimiento; corrija el error antes de reintentar o restaurar el respaldo."; fi' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
    if [[ $SKIP_SUPERVISOR -eq 0 ]]; then
        step "Pausando el programador y el worker de Supervisor"
        for process in "${processes[@]}"; do
            case "$(supervisor_state "$process")" in
                STOPPED|EXITED|FATAL) ;;
                RUNNING|STARTING|BACKOFF|STOPPING) supervisorctl stop "$process" ;;
                *) die "No fue posible detener $process. Revise Supervisor." ;;
            esac
        done
    fi

    install_php_dependencies
    build_assets

    step "Aplicando migraciones pendientes"
    artisan migrate --force
    step "Reconstruyendo cachés y verificando la aplicación"
    for command in config:cache route:cache view:cache event:cache; do
        artisan "$command"
    done
    artisan about --only=environment

    if [[ $SKIP_SUPERVISOR -eq 0 ]]; then
        step "Iniciando el worker y el programador"
        supervisorctl start "$NAME-worker" "$NAME-scheduler"
        supervisorctl status "${processes[@]}"
    fi
    artisan up
    update_complete=1
    echo "SmartGate quedó actualizado en $DIR. No se modificaron .env ni las configuraciones de servicios."
    exit 0
fi

# --- .env ------------------------------------------------------------------
ENV_FILE="$DIR/.env"
FIRST_INSTALL=0
if [[ ! -f "$ENV_FILE" ]]; then
    FIRST_INSTALL=1
    cp "$DIR/.env.example" "$ENV_FILE"
fi

env_get() {
    local line
    line="$(grep -m1 "^$1=" "$ENV_FILE" || true)"
    line="${line#*=}"
    line="${line#\"}"
    printf '%s' "${line%\"}"
}
env_set() {
    # Values never contain quotes, backslashes or "$", so double quotes are enough.
    local value="$2"
    [[ "$value" =~ ^[A-Za-z0-9_./:@+=-]*$ ]] || value="\"$value\""
    KEY="$1" LINE="$1=$value" awk '
        index($0, ENVIRON["KEY"] "=") == 1 { if (!done) print ENVIRON["LINE"]; done = 1; next }
        { print }
        END { if (!done) print ENVIRON["LINE"] }
    ' "$ENV_FILE" > "$ENV_FILE.tmp"
    cat "$ENV_FILE.tmp" > "$ENV_FILE"
    rm -f "$ENV_FILE.tmp"
}

step "Configurando .env"
SCHEME=$([[ $HTTPS -eq 1 ]] && echo https || echo http)
if [[ $FIRST_INSTALL -eq 1 ]]; then
    env_set APP_ENV production
    env_set APP_DEBUG false
    env_set LOG_LEVEL warning
fi
env_set APP_URL "$SCHEME://$DOMAIN"
env_set SESSION_SECURE_COOKIE "$([[ $HTTPS -eq 1 ]] && echo true || echo false)"
env_set DB_CONNECTION mysql
env_set DB_HOST "$DB_HOST"
env_set DB_PORT "$DB_PORT"
env_set DB_DATABASE "$DB_NAME"
env_set DB_USERNAME "$DB_USER"
if [[ -z "$DB_PASSWORD" ]]; then
    DB_PASSWORD="$(env_get DB_PASSWORD)"
    if [[ -z "$DB_PASSWORD" ]]; then
        [[ $CREATE_DB -eq 1 ]] || die "Indique --db-password o use --create-db para generar una."
        DB_PASSWORD="$(random_secret 32)"
    fi
fi
env_set DB_PASSWORD "$DB_PASSWORD"
[[ -n "$(env_get DB_QUEUE_RETRY_AFTER)" ]] || env_set DB_QUEUE_RETRY_AFTER 1860
if [[ -z "$(env_get BACKUP_ARCHIVE_PASSWORD)" ]]; then
    env_set BACKUP_ARCHIVE_PASSWORD "$(random_secret 40)"
    warn "Se generó BACKUP_ARCHIVE_PASSWORD en $ENV_FILE. Guárdela en un lugar seguro: sin ella no podrá abrir los respaldos."
fi
[[ -n "$(env_get APP_KEY)" ]] || env_set APP_KEY "base64:$(openssl rand -base64 32)"
chown "$CODE_OWNER:$WEB_GROUP" "$ENV_FILE"
chmod 640 "$ENV_FILE"

# --- Base de datos ---------------------------------------------------------
if [[ $CREATE_DB -eq 1 ]]; then
    step "Creando base de datos $DB_NAME y usuario $DB_USER"
    command -v mysql >/dev/null || die "Falta el cliente mysql."
    sql_password="${DB_PASSWORD//\\/\\\\}"
    sql_password="${sql_password//\'/\\\'}"
    {
        echo "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
        for host in localhost 127.0.0.1; do
            echo "CREATE USER IF NOT EXISTS '$DB_USER'@'$host' IDENTIFIED BY '$sql_password';"
            echo "ALTER USER '$DB_USER'@'$host' IDENTIFIED BY '$sql_password';"
            echo "GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'$host';"
        done
        echo "FLUSH PRIVILEGES;"
    } | mysql --protocol=socket -uroot
fi

# --- Permisos --------------------------------------------------------------
step "Ajustando permisos de storage/"
chown -R "$WEB_USER:$WEB_GROUP" "$DIR/storage"
find "$DIR/storage" -type d -exec chmod 2775 {} +
find "$DIR/storage" -type f -exec chmod 664 {} +
# The code owner may run Artisan by hand; give it access too without world permissions.
if [[ "$CODE_OWNER" != root ]] && command -v setfacl >/dev/null; then
    setfacl -R -m "u:$CODE_OWNER:rwX" -m "d:u:$CODE_OWNER:rwX" -m "d:u:$WEB_USER:rwX" "$DIR/storage"
fi
prepare_bootstrap_cache

# --- Dependencias y compilación --------------------------------------------
install_php_dependencies
build_assets

# --- Aplicación ------------------------------------------------------------
step "Preparando la aplicación"
artisan migrate --force --seed
artisan optimize

if [[ -n "$ADMIN_EMAIL" ]]; then
    if [[ -t 0 ]]; then
        step "Creando el administrador $ADMIN_EMAIL"
        artisan smartgate:admin "$ADMIN_EMAIL" --name="$ADMIN_NAME"
    else
        warn "No hay terminal interactiva; cree el administrador con: sudo -u $WEB_USER php $DIR/artisan smartgate:admin $ADMIN_EMAIL"
    fi
fi

# --- Apache ----------------------------------------------------------------
if [[ $SKIP_APACHE -eq 0 ]]; then
    step "Configurando Apache ($DOMAIN)"
    sed -e "s#/var/www/html/smartGate#$DIR#g" \
        -e "s#smartgate\.localhost#$DOMAIN#g" \
        -e "s#smartgate-\(error\|access\)\.log#$NAME-\1.log#g" \
        "$DIR/deploy/apache/smartgate.conf" > "/etc/apache2/sites-available/$NAME.conf"
    a2enmod rewrite >/dev/null
    a2ensite "$NAME.conf" >/dev/null
    apache2ctl configtest
    systemctl reload apache2
fi

# --- Worker y scheduler ----------------------------------------------------
if [[ $SKIP_SUPERVISOR -eq 0 ]]; then
    step "Configurando Supervisor (worker y scheduler)"
    sed -e "s#/var/www/html/smartGate#$DIR#g" \
        -e "s#^user=www-data#user=$WEB_USER#" \
        -e "s#/usr/bin/php#$(command -v php)#g" \
        -e "s#smartgate-\(worker\|scheduler\)#$NAME-\1#g" \
        "$DIR/deploy/supervisor/smartgate.conf" > "/etc/supervisor/conf.d/$NAME.conf"
    systemctl enable --now supervisor >/dev/null 2>&1 || true
    supervisorctl reread >/dev/null
    supervisorctl update
    # Running workers keep old code in memory; restart them after an update.
    artisan queue:restart >/dev/null
    supervisorctl restart "$NAME-scheduler" >/dev/null
    sleep 3
    supervisorctl status "$NAME-worker" "$NAME-scheduler"
fi

# --- Verificación ----------------------------------------------------------
step "Verificación"
artisan about --only=environment
if [[ $SKIP_APACHE -eq 0 ]] && command -v curl >/dev/null; then
    status="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $DOMAIN" "http://127.0.0.1/login" || true)"
    echo "GET http://$DOMAIN/login -> HTTP $status"
fi

cat <<EOF

SmartGate quedó instalado en $DIR ($SCHEME://$DOMAIN).
Siguientes pasos:
  - Inicie sesión y configure Configuración > HikCentral (URL, Key, Secret, huella del certificado y recursos a sincronizar).
  - Configure SMTP, zona horaria y respaldos desde Configuración.
EOF
[[ $HTTPS -eq 0 ]] || echo "  - Instale el certificado TLS del sitio, por ejemplo: sudo certbot --apache -d $DOMAIN"
[[ -n "$ADMIN_EMAIL" ]] || printf '  - Cree la primera cuenta: sudo %q --create-admin --web-user %q --admin-email admin@su-dominio.com\n' "$DIR/deploy/install.sh" "$WEB_USER"
