#!/usr/bin/env bash
# Instalador de SmartGate para Ubuntu/Debian con Apache, MySQL y Supervisor.
# Instala desde cero o actualiza una instalación existente; puede ejecutarse de nuevo sin perder .env ni datos.
set -euo pipefail

usage() {
    cat <<'EOF'
Uso: sudo deploy/install.sh [opciones]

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

while [[ $# -gt 0 ]]; do
    case "$1" in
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

[[ $EUID -eq 0 ]] || die "Ejecute el instalador con sudo."
[[ "$NAME" =~ ^[a-z0-9][a-z0-9-]*$ ]] || die "--name solo admite minúsculas, dígitos y guiones."
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || die "--domain no es válido."
[[ "$DB_PASSWORD" != *[\'\"\\\$\`[:space:]]* ]] || die "--db-password no puede contener comillas, \\, \$, \` ni espacios."
[[ "$DB_NAME" =~ ^[A-Za-z0-9_]+$ && "$DB_USER" =~ ^[A-Za-z0-9_]+$ ]] || die "--db-name y --db-user solo admiten letras, dígitos y guiones bajos."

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

as_owner() {
    if [[ "$CODE_OWNER" == root ]]; then
        env COMPOSER_ALLOW_SUPERUSER=1 "$@"
    else
        runuser -u "$CODE_OWNER" -- env HOME="$(getent passwd "$CODE_OWNER" | cut -d: -f6)" "$@"
    fi
}
artisan() { runuser -u "$WEB_USER" -- php "$DIR/artisan" "$@"; }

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
command -v node >/dev/null && command -v npm >/dev/null || die "Faltan Node.js 22.12+ y npm."
node -e 'const [a,b]=process.versions.node.split(".").map(Number); process.exit(a>22||(a===22&&b>=12)?0:1)' \
    || die "Vite requiere Node.js 22.12 o superior (instalado: $(node -v)). Instálelo, por ejemplo, desde NodeSource."
command -v mysqldump >/dev/null || die "Falta mysqldump (paquete mysql-client); se necesita para los respaldos."
[[ $SKIP_APACHE -eq 1 ]] || command -v a2ensite >/dev/null || die "Falta Apache 2 (o use --skip-apache)."
[[ $SKIP_SUPERVISOR -eq 1 ]] || command -v supervisorctl >/dev/null || die "Falta Supervisor (o use --skip-supervisor)."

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
chown "$CODE_OWNER:$WEB_USER" "$ENV_FILE"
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

# --- Dependencias y compilación --------------------------------------------
step "Instalando dependencias de PHP"
as_owner composer install --no-dev --optimize-autoloader --no-interaction --no-progress --working-dir="$DIR"

step "Compilando la interfaz"
as_owner npm ci --prefix "$DIR" --no-audit --no-fund
as_owner npm run build --prefix "$DIR"

# --- Permisos --------------------------------------------------------------
step "Ajustando permisos de storage/ y bootstrap/cache/"
for path in storage bootstrap/cache; do
    chown -R "$WEB_USER:$WEB_USER" "$DIR/$path"
    find "$DIR/$path" -type d -exec chmod 2775 {} +
    find "$DIR/$path" -type f -exec chmod 664 {} +
done
# The code owner may run Artisan by hand; give it access too without world permissions.
if [[ "$CODE_OWNER" != root ]] && command -v setfacl >/dev/null; then
    setfacl -R -m "u:$CODE_OWNER:rwX" -m "d:u:$CODE_OWNER:rwX" -m "d:u:$WEB_USER:rwX" "$DIR/storage" "$DIR/bootstrap/cache"
fi

# --- Aplicación ------------------------------------------------------------
step "Preparando la aplicación"
# Not optimize:clear: it also empties the database cache, whose table does not exist on a fresh install.
for command in config:clear route:clear view:clear event:clear; do
    artisan "$command" >/dev/null
done
artisan migrate --force --seed
artisan optimize

if [[ -n "$ADMIN_EMAIL" ]]; then
    if [[ -t 0 ]]; then
        step "Creando el administrador $ADMIN_EMAIL"
        artisan smartgate:admin "$ADMIN_EMAIL" --name="$ADMIN_NAME" \
            || warn "No se creó el administrador (puede que ya exista). Revise el mensaje anterior."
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
[[ -n "$ADMIN_EMAIL" ]] || echo "  - Cree el administrador: sudo -u $WEB_USER php $DIR/artisan smartgate:admin admin@su-dominio.com"
