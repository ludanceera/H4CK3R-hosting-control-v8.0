#!/usr/bin/env bash
# Единая подготовка Linux-сервера для панели (Ubuntu/Debian + Apache 2.4).
# Запускается один раз от root после заливки файлов и до/после веб-установщика:
#   sudo bash /var/www/html/panel/setup.sh
set -euo pipefail

WEB_USER="${WEB_USER:-www-data}"
WEB_GROUP="${WEB_GROUP:-www-data}"
APACHE_SERVICE="${APACHE_SERVICE:-apache2}"

PANEL_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
HELPER="$PANEL_DIR/backend/bin/panel-ops"
CONFIG_DIR="$PANEL_DIR/backend/config"
STORAGE_DIR="$PANEL_DIR/storage"

if [ "$(id -u)" -ne 0 ]; then
    echo "Запустите скрипт от root: sudo bash $0" >&2
    exit 1
fi

if [ ! -f "$HELPER" ] || [ ! -f "$CONFIG_DIR/config.php" ]; then
    echo "Не найдены backend/bin/panel-ops или backend/config/config.php в $PANEL_DIR" >&2
    exit 1
fi

case "$PANEL_DIR" in
    *" "*|*"'"*|*","*|*":"*)
        echo "Путь $PANEL_DIR содержит пробелы/кавычки/запятые — перенесите панель в простой путь." >&2
        exit 1
        ;;
esac

if ! id "$WEB_USER" >/dev/null 2>&1; then
    echo "Пользователь $WEB_USER не найден." >&2
    exit 1
fi

echo "[1/5] Права на файлы панели..."
chown -R "root:$WEB_GROUP" "$PANEL_DIR"
chmod -R u+rwX,go+rX,go-w "$PANEL_DIR"

# Родительский webroot не должен принадлежать www-data (иначе веб-сервер может
# переименовать/подменить каталог panel).
if [ "$(dirname "$PANEL_DIR")" = "/var/www/html" ]; then
    chown root:root "/var/www/html"
    chmod 0755 "/var/www/html"
fi

mkdir -p "$STORAGE_DIR/logs" "$STORAGE_DIR/tmp" "$STORAGE_DIR/certs"
chown -R "$WEB_USER:$WEB_GROUP" "$STORAGE_DIR"
find "$STORAGE_DIR" -type d -exec chmod 0750 {} +
find "$STORAGE_DIR" -type f -exec chmod 0640 {} +

# Каталоги сайтов и бэкапов (пути берём из config.local.php, если панель уже настроена).
SITES_DIR="/var/www/html/user_sites"
BACKUPS_DIR="/var/www/html/backups"
if [ -f "$CONFIG_DIR/config.local.php" ] && command -v php >/dev/null 2>&1; then
    PANEL_PATHS="$(php -r '$c = @include $argv[1]; if (is_array($c)) { echo $c["paths"]["sites"] ?? "", "\n", $c["paths"]["backups"] ?? ""; }' "$CONFIG_DIR/config.local.php" 2>/dev/null || true)"
    P_SITES="$(printf '%s\n' "$PANEL_PATHS" | sed -n '1p')"
    P_BACKUPS="$(printf '%s\n' "$PANEL_PATHS" | sed -n '2p')"
    if [ -n "$P_SITES" ]; then SITES_DIR="$P_SITES"; fi
    if [ -n "$P_BACKUPS" ]; then BACKUPS_DIR="$P_BACKUPS"; fi
fi

for DIR in "$SITES_DIR" "$BACKUPS_DIR"; do
    mkdir -p "$DIR"
    chown -R "$WEB_USER:$WEB_GROUP" "$DIR"
    chmod 0750 "$DIR"
done

chown root:root "$HELPER"
chmod 0750 "$HELPER"

if [ -f "$CONFIG_DIR/install.lock" ]; then
    # Панель уже установлена: фиксируем конфиг, чтобы helper прошёл проверки безопасности.
    chown "root:$WEB_GROUP" "$CONFIG_DIR"
    chmod 0750 "$CONFIG_DIR"
    for f in config.php config.local.php install.lock install.key; do
        if [ -f "$CONFIG_DIR/$f" ]; then
            chown "root:$WEB_GROUP" "$CONFIG_DIR/$f"
            chmod 0640 "$CONFIG_DIR/$f"
        fi
    done
else
    # До установки веб-сервер должен иметь возможность создать config.local.php.
    # После установки установщик сам вызовет panel-ops finalize-config и закроет права.
    chown "root:$WEB_GROUP" "$CONFIG_DIR"
    chmod 0770 "$CONFIG_DIR"
    chown "root:$WEB_GROUP" "$CONFIG_DIR/config.php"
    chmod 0644 "$CONFIG_DIR/config.php"
    if [ -f "$CONFIG_DIR/config.local.php" ]; then
        chown "root:$WEB_GROUP" "$CONFIG_DIR/config.local.php"
        chmod 0640 "$CONFIG_DIR/config.local.php"
    fi
    if [ -f "$CONFIG_DIR/install.key" ]; then
        chown "root:$WEB_GROUP" "$CONFIG_DIR/install.key"
        chmod 0640 "$CONFIG_DIR/install.key"
    fi
fi

echo "[2/5] Правило sudoers для $WEB_USER..."
if ! grep -Eq '^[[:space:]]*[@#]includedir[[:space:]]+/etc/sudoers\.d' /etc/sudoers; then
    echo "В /etc/sudoers не подключён /etc/sudoers.d — добавьте: @includedir /etc/sudoers.d" >&2
    exit 1
fi

SUDOERS_FILE="/etc/sudoers.d/panel-ops"
TMP_SUDOERS="$(mktemp)"
printf '%s ALL=(root) NOPASSWD: %s *\n' "$WEB_USER" "$HELPER" > "$TMP_SUDOERS"
if command -v visudo >/dev/null 2>&1; then
    if ! visudo -cf "$TMP_SUDOERS" >/dev/null; then
        rm -f "$TMP_SUDOERS"
        echo "visudo отклонил правило sudoers." >&2
        exit 1
    fi
fi
cp "$TMP_SUDOERS" "$SUDOERS_FILE"
chown root:root "$SUDOERS_FILE"
chmod 0440 "$SUDOERS_FILE"
rm -f "$TMP_SUDOERS"

echo "[3/5] Проверка sandbox Apache (Ubuntu 26.04+: sudoers / ProtectSystem / JIT / Proc)..."
if command -v systemctl >/dev/null 2>&1 && systemctl cat "$APACHE_SERVICE.service" >/dev/null 2>&1; then
    UNIT_TEXT="$(systemctl cat "$APACHE_SERVICE.service" 2>/dev/null || true)"

    NEED_SUDOERS_FIX=0
    if printf '%s\n' "$UNIT_TEXT" | grep -Eq 'InaccessiblePaths=.*sudoers'; then
        NEED_SUDOERS_FIX=1
    fi
    NEED_WRITE_FIX=0
    if printf '%s\n' "$UNIT_TEXT" | grep -Eq 'ProtectSystem=(full|strict)'; then
        NEED_WRITE_FIX=1
    fi
    NEED_JIT_FIX=0
    if printf '%s\n' "$UNIT_TEXT" | grep -Eq 'MemoryDenyWriteExecute=(yes|true)'; then
        NEED_JIT_FIX=1
    fi
    NEED_PROC_FIX=0
    if printf '%s\n' "$UNIT_TEXT" | grep -Eq 'ProtectProc=(invisible|ptraceable)|ProcSubset=pid'; then
        NEED_PROC_FIX=1
    fi

    if [ "$NEED_SUDOERS_FIX" -eq 1 ] || [ "$NEED_WRITE_FIX" -eq 1 ] || [ "$NEED_JIT_FIX" -eq 1 ] || [ "$NEED_PROC_FIX" -eq 1 ]; then
        DROPIN_DIR="/etc/systemd/system/${APACHE_SERVICE}.service.d"
        DROPIN="$DROPIN_DIR/zz-panel-ops.conf"
        mkdir -p "$DROPIN_DIR"
        CLEAN_INACCESSIBLE="$(printf '%s\n' "$UNIT_TEXT" \
            | sed -n 's/^[[:space:]]*InaccessiblePaths=//p' \
            | sed 's/^[[:space:]]*//;s/[[:space:]]*$//' \
            | grep -v 'sudoers' \
            | awk 'NF && !seen[$0]++' \
            || true)"

        {
            echo "[Service]"
            if [ "$NEED_SUDOERS_FIX" -eq 1 ]; then
                echo "# Возвращаем Apache доступ к /etc/sudoers и /etc/sudoers.d"
                echo "InaccessiblePaths="
                if [ -n "$CLEAN_INACCESSIBLE" ]; then
                    printf '%s\n' "$CLEAN_INACCESSIBLE" | while IFS= read -r entry; do
                        if [ -n "$entry" ]; then
                            echo "InaccessiblePaths=$entry"
                        fi
                    done
                fi
            fi
            if [ "$NEED_WRITE_FIX" -eq 1 ]; then
                # Только /etc/apache2: ProtectSystem=full не трогает /var, а отдельные
                # ReadWritePaths для /var/www создают bind-mount и ломают rename() (EXDEV).
                echo "# panel-ops пишет vhost-ы в /etc/apache2"
                echo "ReadWritePaths=/etc/apache2"
            fi
            if [ "$NEED_JIT_FIX" -eq 1 ]; then
                echo "# без этого PHP CLI helper-а ругается на PCRE JIT"
                echo "MemoryDenyWriteExecute=no"
            fi
            if [ "$NEED_PROC_FIX" -eq 1 ]; then
                # Аналитика панели читает /proc/meminfo, /proc/stat, /proc/net/dev и ps;
                # ProcSubset=pid/ProtectProc=invisible скрывают их от Apache.
                echo "# открываем /proc для панели аналитики"
                echo "ProtectProc=default"
                echo "ProcSubset=all"
            fi
        } > "$DROPIN"

        chmod 0644 "$DROPIN"
        systemctl daemon-reload
        if apache2ctl configtest >/dev/null 2>&1; then
            if systemctl restart "$APACHE_SERVICE" >/dev/null 2>&1; then
                echo "    Создан $DROPIN и Apache перезапущен."
            else
                echo "    ВНИМАНИЕ: не удалось перезапустить $APACHE_SERVICE (см. journalctl -xeu $APACHE_SERVICE)." >&2
            fi
        else
            echo "    ВНИМАНИЕ: apachectl configtest не прошёл — Apache не перезапускался." >&2
            apache2ctl configtest >&2 || true
        fi
    else
        echo "    Дополнительные настройки systemd не требуются."
    fi
else
    echo "    systemd/apache2 не обнаружены — шаг пропущен."
fi

echo "[4/5] Защита Apache: листинги, служебные каталоги, .sh, HTTP->HTTPS..."
if [ -d /etc/apache2/conf-available ] && [ -d /etc/apache2/conf-enabled ]; then
    if command -v a2enmod >/dev/null 2>&1; then
        a2enmod -q rewrite >/dev/null 2>&1 || true
    fi

    HARDENING_CONF="/etc/apache2/conf-available/zz-panel-hardening.conf"
    {
        echo "# Сгенерировано setup.sh панели"
        echo "ServerTokens Prod"
        echo "ServerSignature Off"
        echo "TraceEnable Off"
        echo
        echo "<Directory /var/www/html>"
        echo "    Options -Indexes"
        echo "</Directory>"
        echo
        echo '<DirectoryMatch "^/var/www/html/panel/(backend|storage)(/|$)">'
        echo "    Require all denied"
        echo "</DirectoryMatch>"
        echo
        echo '<FilesMatch "\.(sh|bash)$">'
        echo "    Require all denied"
        echo "</FilesMatch>"
    } > "$HARDENING_CONF"
    chmod 0644 "$HARDENING_CONF"
    if [ ! -e /etc/apache2/conf-enabled/zz-panel-hardening.conf ]; then
        ln -s ../conf-available/zz-panel-hardening.conf /etc/apache2/conf-enabled/zz-panel-hardening.conf
    fi

    # Default vhost порта 80 больше не отдаёт /var/www/html (листинг backups/user_sites/panel):
    # все неописанные Host-ы редиректятся на https://<тот же host>.
    DEFAULT_SITE="/etc/apache2/sites-available/000-default.conf"
    if [ -f "$DEFAULT_SITE" ] && ! grep -q 'panel-http-redirect' "$DEFAULT_SITE"; then
        cp -a "$DEFAULT_SITE" "${DEFAULT_SITE}.bak.$(date +%Y%m%d%H%M%S)"
        cat > "$DEFAULT_SITE" <<'EOF'
# panel-http-redirect
<VirtualHost *:80>
    ServerName _
    RewriteEngine On
    RewriteCond %{HTTPS} !=on
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [R=301,L]
</VirtualHost>
EOF
        echo "    000-default.conf заменён на редирект HTTP->HTTPS (бэкап рядом)."
    fi

    # Симлинки sites-enabled, испорченные sed -i (обычные файлы вместо ссылок).
    if [ -d /etc/apache2/sites-enabled ] && [ -d /etc/apache2/sites-available ]; then
        for SITE_LINK in /etc/apache2/sites-enabled/*.conf; do
            [ -e "$SITE_LINK" ] || continue
            if [ ! -L "$SITE_LINK" ] && [ -f "$SITE_LINK" ]; then
                SITE_BASE="$(basename "$SITE_LINK")"
                if [ -f "/etc/apache2/sites-available/$SITE_BASE" ]; then
                    rm -f "$SITE_LINK"
                    ln -s "../sites-available/$SITE_BASE" "$SITE_LINK"
                    echo "    Восстановлен симлинк: $SITE_BASE"
                fi
            fi
        done
    fi

    if command -v apache2ctl >/dev/null 2>&1 && apache2ctl configtest >/dev/null 2>&1; then
        systemctl reload "$APACHE_SERVICE" 2>/dev/null || true
        echo "    Apache перенастроен и перезагружен."
    else
        echo "    ВНИМАНИЕ: apache2ctl configtest не прошёл — проверьте конфигурацию Apache." >&2
    fi
else
    echo "    Apache conf-available не найден — шаг пропущен."
fi

echo "[5/5] Готово."
if [ -f "$CONFIG_DIR/install.lock" ]; then
    echo "Панель уже установлена. Проверка helper:"
    sudo -u "$WEB_USER" /usr/bin/sudo.ws -n "$HELPER" reload 2>/dev/null \
        || sudo -u "$WEB_USER" sudo -n "$HELPER" reload
else
    echo "Теперь откройте веб-установщик: https://<домен-админки>/install.php?key=ВАШ_КЛЮЧ"
    echo "Ключ install.key создаётся в backend/config/install.key."
fi
