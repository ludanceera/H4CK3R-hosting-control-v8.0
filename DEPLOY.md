# H4CK3R Panel — развёртывание на сервере

Панель управления хостингом на PHP 8 + MySQL/MariaDB. Публичная часть (`frontend/mainsite`)
работает как обычный сайт, админка — по адресу `/frontend/admin/`.

Документ описывает production-установку на Linux (пример — Ubuntu 24.04 + Apache 2.4 +
MariaDB), ручную настройку Nginx, TLS, sudoers для управления vhost-ами, резервное
копирование и проверку безопасности.

> Панель не является хостингом «из коробки»: она управляет файлами сайтов, базами данных
> и vhost-ами на одном сервере. DNS, TLS-сертификаты, почта и FTP настраиваются отдельно.

---

## 1. Что понадобится

### Сервер

- Linux-сервер с root/sudo (Ubuntu 22.04/24.04 или Debian 12).
- Статический IP и доступ к DNS-зоне домена.
- 2 ГБ RAM и 10 ГБ диска — минимум для панели и нескольких небольших сайтов.

### Программное обеспечение

| Компонент | Версия | Примечание |
|---|---|---|
| PHP | 8.0+ (рекомендуется 8.2/8.3) | `pdo`, `pdo_mysql`, `openssl`, `mbstring`, `json`, `session` |
| MySQL / MariaDB | MySQL 5.7+ / MariaDB 10.3+ | InnoDB, utf8mb4 |
| Apache | 2.4 | `mod_rewrite`, `mod_headers`, `mod_ssl` |
| PHP CLI | та же версия | нужен для `backend/bin/panel-ops` |
| sudo | — | только для запуска helper-скрипта от root |

Дополнительно для сайтов пользователей обычно нужны `php-curl`, `php-xml`, `php-zip`,
`php-gd`, `php-intl`.

### Домены и DNS

Пример ниже использует:

- `example.com` — основной домен (портфолио);
- `admin.example.com` — панель;
- `*.example.com` — сайты пользователей (`demo.example.com`).

Создайте DNS-записи:

```dns
example.com.        A      203.0.113.10
admin.example.com.  A      203.0.113.10
*.example.com.      A      203.0.113.10
```

Если есть IPv6 — добавьте соответствующие `AAAA`. Wildcard-запись нужна потому, что
каждый новый сайт получает собственный поддомен.

---

## 2. Быстрая установка на Ubuntu/Debian + Apache

### 2.1. Пакеты

```bash
sudo apt update
sudo apt install -y \
  apache2 mariadb-server \
  php php-cli php-mysql php-mbstring php-xml php-curl php-zip php-gd php-intl \
  libapache2-mod-php

sudo a2enmod rewrite headers ssl
sudo systemctl restart apache2
```

Если планируется PHP-FPM вместо `mod_php`:

```bash
sudo apt install -y php8.3-fpm libapache2-mod-fcgid
sudo a2enmod proxy_fcgi setenvif
sudo a2enconf php8.3-fpm
```

### 2.2. Каталоги

Рекомендуемая схема:

```text
/var/www/html/panel/          # код панели (DocumentRoot админки)
/var/www/html/user_sites/     # сайты пользователей (вне DocumentRoot)
/var/www/html/backups/        # резервные копии удалённых сайтов
```

```bash
sudo mkdir -p /var/www/html/panel /var/www/html/user_sites /var/www/html/backups
```

Скопируйте содержимое папки `test/` в `/var/www/html/panel/`:

```bash
sudo rsync -a --exclude 'backend/config/config.local.php' \
  --exclude 'backend/config/install.lock' \
  ./test/ /var/www/html/panel/
```

Если панель разворачивается из git, добавьте `test/` в репозиторий, а `config.local.php`,
`install.lock`, `storage/logs/*`, `user_sites/*` и `backups/*` — в `.gitignore`
(этот файл уже есть в проекте).

### 2.3. Права доступа

Код принадлежит root, веб-серверу нужна запись только в `backend/config` и `storage`.
Каталоги сайтов и бэкапов должны быть доступны `www-data`.

```bash
sudo chown -R root:www-data /var/www/html/panel
sudo find /var/www/html/panel -type d -exec chmod 755 {} \;
sudo find /var/www/html/panel -type f -exec chmod 644 {} \;

sudo chown -R www-data:www-data \
  /var/www/html/panel/backend/config \
  /var/www/html/panel/storage

sudo chmod 750 /var/www/html/panel/backend/config /var/www/html/panel/storage
sudo chmod 750 /var/www/html/panel/storage/logs /var/www/html/panel/storage/tmp

sudo chown -R www-data:www-data /var/www/html/user_sites /var/www/html/backups
sudo chmod 750 /var/www/html/user_sites /var/www/html/backups

# каталог пользовательских SSL-сертификатов сайтов (fullchain.pem + privkey.pem)
sudo mkdir -p /var/www/html/panel/storage/certs
sudo chown -R www-data:www-data /var/www/html/panel/storage/certs
sudo chmod 750 /var/www/html/panel/storage/certs
```

Сертификаты сайтов загружаются в панели на вкладке «SSL» настроек сайта и хранятся
в `/var/www/html/panel/storage/certs/<site>/` (`fullchain.pem`, `privkey.pem`).
`panel-ops` под root читает их и добавляет в vhost блок `*:443`. Каталог закрыт от
веб-доступа правилом `.htaccess`; если используете Nginx — закройте `/storage` и
`/backend` в конфиге (см. раздел 5).

Файлы, созданные установщиком (`config.local.php`, `install.lock`), должны иметь права
`0640` и владельца `www-data`.

### 2.4. База данных панели

```bash
sudo mariadb
```

```sql
CREATE DATABASE panel_auth
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE USER 'panel_user'@'localhost' IDENTIFIED BY 'СЛОЖНЫЙ_ПАРОЛЬ_1';
GRANT ALL PRIVILEGES ON panel_auth.* TO 'panel_user'@'localhost';

-- Отдельный пользователь для создания БД сайтов.
CREATE USER 'panel_provision'@'localhost' IDENTIFIED BY 'СЛОЖНЫЙ_ПАРОЛЬ_2';
GRANT CREATE ON *.* TO 'panel_provision'@'localhost';
GRANT CREATE USER ON *.* TO 'panel_provision'@'localhost';
GRANT ALL PRIVILEGES ON `site\_%`.* TO 'panel_provision'@'localhost' WITH GRANT OPTION;

FLUSH PRIVILEGES;
```

`panel_provision` нужен только если в панели включено создание баз данных для сайтов.
Он не должен иметь прав на `panel_auth` или другие системные базы.

Если панель ставится на тот же сервер, MariaDB должна слушать только localhost:

```ini
# /etc/mysql/mariadb.conf.d/50-server.cnf
bind-address = 127.0.0.1
```

```bash
sudo systemctl restart mariadb
```

### 2.5. Виртуальный хост панели

Создайте `/etc/apache2/sites-available/panel.conf`:

```apache
<VirtualHost *:80>
    ServerName admin.example.com
    ServerAlias panel.example.com
    DocumentRoot /var/www/html/panel

    <Directory /var/www/html/panel>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/panel-error.log
    CustomLog ${APACHE_LOG_DIR}/panel-access.log combined
</VirtualHost>
```

Если сертификат уже получен (см. раздел 4), добавьте HTTPS-блок:

```apache
<VirtualHost *:443>
    ServerName admin.example.com
    ServerAlias panel.example.com
    DocumentRoot /var/www/html/panel

    SSLEngine on
    SSLCertificateFile      /etc/letsencrypt/live/example.com/fullchain.pem
    SSLCertificateKeyFile   /etc/letsencrypt/live/example.com/privkey.pem

    <Directory /var/www/html/panel>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/panel-ssl-error.log
    CustomLog ${APACHE_LOG_DIR}/panel-ssl-access.log combined
</VirtualHost>
```

Публичная часть может жить на основном домене. Два варианта:

**Вариант A — один DocumentRoot на всё** (проще):

```apache
<VirtualHost *:443>
    ServerName example.com
    DocumentRoot /var/www/html/panel
    # ... SSL и Directory как выше ...
</VirtualHost>
```

Тогда `https://example.com/` отдаёт портфолио из `frontend/mainsite`, а админка доступна
по `https://example.com/frontend/admin/`. Для дополнительной защиты можно запретить
`frontend/admin` на основном домене и оставить его только на `admin.example.com`:

```apache
<Directory /var/www/html/panel/frontend/admin>
    Require all denied
</Directory>
```

Этот блок добавляется только в vhost основного домена, не в vhost админки.

> Если и основной домен, и `admin.example.com` открывают портфолио, проверьте:
> vhost панели включён (`a2ensite panel.conf`), в нём указан `ServerName admin.example.com`
> (совпадает с «Доменом админки» из установщика) и Apache перезагружен. Само приложение
> определяет домен админки из `domains.admin` и на `https://admin.example.com/`
> открывает вход в панель, а на основном домене оставляет портфолио.

**Вариант B — отдельные DocumentRoot**:

- `admin.example.com` → `/var/www/html/panel`;
- `example.com` → `/var/www/html/panel/frontend/mainsite`.

Включите сайт и проверьте конфигурацию:

```bash
sudo a2ensite panel.conf
sudo apachectl configtest
sudo systemctl reload apache2
```

### 2.6. Sudoers для управления vhost-ами

Быстрый вариант для всего сразу (права, sudoers, systemd-override для Ubuntu 26.04,
фиксация прав после установки):

```bash
sudo bash /var/www/html/panel/setup.sh
```

Скрипт идемпотентен: его можно запускать повторно после обновления файлов — он не
трогает `config.local.php` и базы данных. Ниже — что он делает вручную.

Панель создаёт и удаляет vhost-ы через `backend/bin/panel-ops`. Скрипт запускается от
`www-data` через `sudo -n`, поэтому ему нужен ровно один разрешённый файл.

```bash
sudo chown root:root /var/www/html/panel/backend/bin/panel-ops
sudo chmod 0750 /var/www/html/panel/backend/bin/panel-ops

sudo tee /etc/sudoers.d/panel-ops >/dev/null <<'EOF'
www-data ALL=(root) NOPASSWD: /var/www/html/panel/backend/bin/panel-ops *
EOF

sudo chmod 0440 /etc/sudoers.d/panel-ops
sudo visudo -cf /etc/sudoers.d/panel-ops
```

Проверка:

```bash
sudo -u www-data sudo -n /var/www/html/panel/backend/bin/panel-ops reload
```

Ожидаемый вывод: `OK`.

> **Ubuntu 26.04+ (важно).** Юнит `apache2.service` в этой версии содержит
> `InaccessiblePaths=-/etc/sudoers` и `InaccessiblePaths=-/etc/sudoers.d`, поэтому
> процесс Apache физически не видит sudoers, и любой `sudo` из PHP возвращает
> `sudo: a password is required` / `I'm sorry www-data...`, хотя из SSH всё работает.
> Создайте drop-in override (не редактируйте `/usr/lib/systemd/system/apache2.service`):
> ```bash
> sudo systemctl edit apache2.service
> ```
> ```ini
> [Service]
> # очистить накопленный список и вернуть всё, кроме sudoers
> InaccessiblePaths=
> InaccessiblePaths=/boot
> InaccessiblePaths=/root
> InaccessiblePaths=-/etc/ssh
> InaccessiblePaths=-/etc/apt
> InaccessiblePaths=-/etc/.git
> InaccessiblePaths=-/etc/.svn
> # panel-ops пишет vhost-ы в /etc/apache2, а юнит монтирует /etc read-only (ProtectSystem=full)
> ReadWritePaths=/etc/apache2
> # иначе PHP CLI в helper-е ругается на pcre JIT: Allocation of JIT memory failed
> MemoryDenyWriteExecute=no
> ```
> ```bash
> sudo systemctl daemon-reload
> sudo systemctl restart apache2
> ```
> После этого проверка `sudo -u www-data sudo -n ... reload` должна выводить `OK`
> и для classic `sudo.ws`, и для `sudo-rs`. Панель автоматически предпочитает classic
> sudo `/usr/bin/sudo.ws`, если он установлен; путь можно задать явно в
> `config.local.php`: `'apache' => ['sudo_path' => '/usr/bin/sudo.ws']`.

Важно:

- путь в sudoers должен совпадать с реальным путём helper-скрипта;
- `panel-ops` и его родительские каталоги не должны быть доступны на запись `www-data`;
- не добавляйте в sudoers `php`, `a2ensite`, `systemctl` или `apachectl` — только helper.

### 2.7. Установщик

1. Сгенерируйте одноразовый ключ:

   ```bash
   KEY=$(php -r "echo bin2hex(random_bytes(16));")
   echo "$KEY"
   ```

2. Запишите его в файл (владелец — `www-data`):

   ```bash
   echo "$KEY" | sudo -u www-data tee /var/www/html/panel/backend/config/install.key >/dev/null
   sudo chmod 640 /var/www/html/panel/backend/config/install.key
   ```

3. Откройте в браузере:

   ```text
   https://admin.example.com/install.php?key=ВАШ_КЛЮЧ
   ```

4. Заполните форму:

   - хост, порт, имя БД и пользователь `panel_user`;
   - если база и пользователь уже созданы вручную — снимите галочку
     «Создать базу и пользователя автоматически»;
   - privileged-пользователь `panel_provision` — только если включено создание БД сайтов;
   - основной домен `example.com`, домен админки `admin.example.com`,
     phpMyAdmin — по желанию;
   - каталоги: `/var/www/html/user_sites` и `/var/www/html/backups`;
   - галочка «Управлять Apache» — после настройки sudoers;
   - логин и пароль администратора (минимум 10 символов).

5. После успешной установки закройте конфиг от записи веб-сервером. Helper
   `panel-ops` запускается от root и подключает `config.local.php`, поэтому этот
   файл и каталог `backend/config` не должны быть доступны `www-data` на запись:

   ```bash
   sudo rm /var/www/html/panel/install.php
   sudo rm -f /var/www/html/panel/backend/config/install.key

   sudo chown root:www-data /var/www/html/panel/backend/config \
     /var/www/html/panel/backend/config/config.php \
     /var/www/html/panel/backend/config/config.local.php \
     /var/www/html/panel/backend/config/install.lock
   sudo chmod 750 /var/www/html/panel/backend/config
   sudo chmod 640 /var/www/html/panel/backend/config/config.local.php \
     /var/www/html/panel/backend/config/install.lock
   ```

   `install.lock` удалять не нужно: он блокирует повторный запуск установщика.
   Если установщик понадобится снова, временно верните `backend/config` владельца
   `www-data` (или выполните установку через CLI), восстановите `install.php` из
   резервной копии и повторите процедуру.

6. Войдите:

   ```text
   https://admin.example.com/frontend/admin/login.php
   ```

### 2.8. Проверка

- Dashboard открывается, графики и часы работают;
- создаётся тестовый сайт `demo` → файлы появляются в
  `/var/www/html/user_sites/<admin>/sites/demo/`;
- vhost `/etc/apache2/sites-available/demo.conf` создан и включён;
- `https://demo.example.com` открывается;
- создаётся и удаляется тестовая БД;
- удаление сайта перемещает каталог в `/var/www/html/backups/`;
- в `storage/logs/panel.log` нет ошибок.

---

## 3. Настройка PHP

Панель загружает файлы до 64 МБ, поэтому лимиты PHP должны быть выше.

Для `mod_php` это уже задано в `.htaccess` панели. Для PHP-FPM создайте
`/etc/php/8.3/fpm/conf.d/99-panel.ini`:

```ini
upload_max_filesize = 100M
post_max_size = 100M
max_execution_time = 300
memory_limit = 256M
```

```bash
sudo systemctl restart php8.3-fpm
sudo systemctl reload apache2
```

Для сайтов пользователей можно использовать отдельный pool PHP-FPM, но это выходит
за рамки панели. Не включайте `open_basedir` для самой панели: ей нужен доступ к
`user_sites` и `backups`. Не отключайте `exec`/`shell_exec` — на них построен helper.

---

## 4. DNS и TLS

### 4.1. Wildcard-сертификат

Для сайтов вида `demo.example.com` удобен один wildcard-сертификат. HTTP-01 не выдаёт
wildcard, поэтому используется DNS-01:

```bash
sudo apt install -y certbot
sudo certbot certonly --manual --preferred-challenges dns \
  -d example.com -d '*.example.com'
```

Certbot попросит создать TXT-запись `_acme-challenge.example.com`. После выпуска
сертификаты появятся в:

```text
/etc/letsencrypt/live/example.com/fullchain.pem
/etc/letsencrypt/live/example.com/privkey.pem
```

Укажите их в `config.local.php`:

```php
'apache' => [
    'enabled' => true,
    'use_helper' => true,
    'cert_path' => '/etc/letsencrypt/live/example.com/fullchain.pem',
    'key_path'  => '/etc/letsencrypt/live/example.com/privkey.pem',
    'ssl'       => true,
],
```

Панель использует этот сертификат для всех новых vhost-ов. При продлении обновляйте
сертификат и перезагружайте Apache. Для автоматического продления с DNS-01 удобно
использовать DNS-плагин Certbot (например, Cloudflare/Route53) и hook:

```bash
sudo certbot renew --deploy-hook "systemctl reload apache2"
```

### 4.2. Если wildcard-сертификата нет

Поставьте `'ssl' => false` в секции `apache` — сайты будут создаваться только с HTTP.
Не оставляйте `cert_path`/`key_path` пустыми при `ssl => true`: helper просто не добавит
HTTPS-блок, и сайт останется на HTTP.

### 4.3. HTTPS для панели

Используйте тот же wildcard-сертификат в vhost панели (раздел 2.5). После проверки
HTTPS можно включить HSTS:

```apache
Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
```

Не включайте HSTS до того, как убедились, что все поддомены работают по HTTPS.

---

## 5. Nginx (альтернатива Apache)

Автоматическое создание vhost-ов в панели реализовано для Apache. При Nginx:

1. В `config.local.php` установите `'apache' => ['enabled' => false]`.
2. Создавайте `server`-блоки для сайтов вручную по путям из таблицы `user_sites`.
3. Не устанавливайте sudoers для `panel-ops` — он не используется.

Пример для панели (`/etc/nginx/sites-available/panel.conf`):

```nginx
server {
    listen 80;
    server_name admin.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name admin.example.com;

    root /var/www/html/panel;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;

    # Служебные каталоги и файлы не должны быть доступны извне.
    location ~ ^/(backend|storage|logs|backups)(/|$) { deny all; }
    location ~ /\. { deny all; }
    location ~* \.(md|log|sql|zip|tar|gz|bak|key|lock|ini|yml|yaml)$ { deny all; }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    client_max_body_size 100m;
}
```

Для сайта пользователя:

```nginx
server {
    listen 443 ssl http2;
    server_name demo.example.com;
    root /var/www/html/user_sites/admin/sites/demo;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/example.com/privkey.pem;

    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
}
```

Проверка и перезагрузка:

```bash
sudo nginx -t
sudo systemctl reload nginx
```

Nginx игнорирует `.htaccess`, поэтому правила безопасности панели нужно продублировать
в `server`-блоке (запрет `backend`, `storage`, `logs`, `backups`, dotfiles и
`config.local.php`). Учтите, что панель не сможет автоматически добавлять домены
сайтов: после добавления домена в интерфейсе создайте для него `server`-блок вручную.

---

## 6. Обслуживание

### 6.1. Логи

- `storage/logs/panel.log` — действия пользователей и ошибки панели;
- `storage/logs/php_errors.log` — ошибки PHP;
- `/var/log/apache2/panel-error.log` — ошибки Apache;
- `/var/log/apache2/<site>-error.log` — ошибки сайтов.

Ротация средствами logrotate:

```conf
# /etc/logrotate.d/panel
/var/www/html/panel/storage/logs/*.log {
    weekly
    rotate 8
    missingok
    notifempty
    compress
    delaycompress
    copytruncate
}
```

### 6.2. Резервное копирование

Панель хранит только метаданные. Отдельно копируйте:

- базу `panel_auth`;
- базы сайтов `site_*`;
- каталог `user_sites`;
- каталог `backups`;
- `config.local.php` (в защищённом месте).

Пример скрипта:

```bash
#!/usr/bin/env bash
set -euo pipefail

STAMP=$(date +%F_%H%M)
DEST="/var/backups/panel/$STAMP"
mkdir -p "$DEST"
chmod 750 "$DEST"

# Метаданные панели
mysqldump --single-transaction --routines --triggers \
  -u panel_backup -p"$PANEL_DB_PASS" panel_auth | gzip > "$DEST/panel_auth.sql.gz"

# Базы сайтов
for db in $(mysql -N -B -u panel_backup -p"$PANEL_DB_PASS" \
  -e "SHOW DATABASES LIKE 'site\\_%'"); do
  mysqldump --single-transaction --routines --triggers \
    -u panel_backup -p"$PANEL_DB_PASS" "$db" | gzip > "$DEST/$db.sql.gz"
done

# Файлы сайтов
tar -C /var/www/html -czf "$DEST/user_sites.tar.gz" user_sites
tar -C /var/www/html -czf "$DEST/backups.tar.gz" backups

# Хранение 14 дней
find /var/backups/panel -mindepth 1 -maxdepth 1 -type d -mtime +14 -exec rm -rf {} +
```

Добавьте задание в cron и обязательно проверяйте восстановление на тестовом сервере.
Пароль `panel_backup` храните в защищённом файле, а не в истории shell.

### 6.3. Обновления

```bash
sudo apt update
sudo apt upgrade
sudo systemctl restart apache2 php8.3-fpm mariadb
```

Перед обновлением панели:

1. Сделайте бэкап `panel_auth`, `user_sites` и `config.local.php`.
2. Скопируйте новые файлы, не перезаписывая `config.local.php`, `install.lock`,
   `storage/logs` и пользовательские сайты.
3. Проверьте `https://admin.example.com/` и создание/удаление тестового сайта.

---

## 7. Безопасность

- [ ] Панель доступна только по HTTPS; HTTP перенаправляется на HTTPS.
- [ ] `install.php` удалён после установки, `install.key` удалён.
- [ ] `config.local.php` имеет права `0640`, принадлежит root, не попадает в git и не отдаётся Apache.
- [ ] Каталог `backend/config` после установки не доступен `www-data` на запись.
- [ ] `backend/`, `storage/`, `logs/`, `backups/` закрыты правилами веб-сервера.
- [ ] `panel-ops` принадлежит root, `0750`, в sudoers только точный путь.
- [ ] У `panel_user` нет прав на другие базы; `panel_provision` ограничен `site\_%`.
- [ ] MariaDB слушает `127.0.0.1`, наружу открыты только 80/443 и SSH.
- [ ] SSH: ключи вместо паролей, root-логин запрещён, fail2ban/UFW настроены.
- [ ] Регулярно обновляются PHP, Apache/Nginx, MariaDB и панель.
- [ ] Настроены бэкапы и проверено восстановление.
- [ ] Логи панели и веб-сервера просматриваются, есть ротация.
- [ ] Пользователи панели получают минимальные лимиты сайтов и не имеют root-доступа.

Пример UFW:

```bash
sudo ufw allow OpenSSH
sudo ufw allow 'Apache Full'
sudo ufw enable
sudo ufw status
```

Если панель стоит за reverse proxy, включите `security.cookie_secure = true` и
убедитесь, что прокси передаёт `X-Forwarded-Proto: https`. Панель доверяет
`REMOTE_ADDR` для ограничения сессии по IP; при работе через прокси настройте
доверенные прокси на уровне веб-сервера.

---

## 8. Диагностика

### Установщик отвечает 403

- Проверьте, что открываете `install.php?key=...` с правильным ключом.
- Если есть `backend/config/install.lock`, установка уже завершена. Удаляйте lock
  только осознанно, через SSH.

### После входа снова открывается страница логина

- Очистите cookie `PANEL_SESSID`.
- Проверьте, что время PHP и MySQL согласовано. Панель хранит срок сессии в часах
  MySQL (`DATE_ADD(NOW(), ...)`), но сильное расхождение часов сервера и БД всё равно
  приведёт к проблемам.
- Убедитесь, что `storage/logs/php_errors.log` не содержит ошибок подключения к БД.

### Сайт создан, но статус `pending`

- Включена ли галочка «Управлять Apache» и `apache.enabled` в `config.local.php`?
- Работает ли helper:

  ```bash
  sudo -u www-data sudo -n /var/www/html/panel/backend/bin/panel-ops reload
  ```

- Проверьте `apachectl configtest` и лог панели.
- Убедитесь, что каталог сайта находится внутри `paths.sites`: helper откажется
  работать с путём вне этого каталога.
- Если helper пишет `Config directory must not be writable...` или
  `config.local.php must not be owned by www-data`, выполните команды из шага 5
  раздела 2.7: после установки конфиг должен принадлежать root.

### Не создаётся база данных сайта

- Проверьте, что `database.create_enabled = true`.
- Проверьте grants `panel_provision` и подключение к MySQL по `127.0.0.1`.
- Посмотрите `storage/logs/panel.log` и `php_errors.log`.

### Ошибка 500 «Конфигурация панели отсутствует»

Файл `backend/config/config.local.php` удалён или недоступен. Восстановите его из бэкапа.
Если нужно переустановить панель, удалите `backend/config/install.lock`, восстановите
`install.php` и запустите установку заново.

### Сайт открывается по HTTP, но не по HTTPS

- Проверьте wildcard DNS `*.example.com`.
- Проверьте, что vhost создан в `/etc/apache2/sites-available/<site>.conf` и включён.
- Проверьте, что `cert_path` и `key_path` существуют и читаемы root.
- Выполните `sudo apachectl configtest && sudo systemctl reload apache2`.

---

## 9. Удаление

1. Сделайте резервную копию.
2. Снимите vhost-ы сайтов и панели:

   ```bash
   sudo a2dissite $(basename -s .conf /etc/apache2/sites-enabled/*.conf)
   sudo systemctl reload apache2
   ```

3. Удалите sudoers-файл:

   ```bash
   sudo rm /etc/sudoers.d/panel-ops
   ```

4. Удалите базы:

   ```sql
   DROP DATABASE panel_auth;
   DROP DATABASE IF EXISTS site_demo;
   DROP USER 'panel_user'@'localhost';
   DROP USER 'panel_provision'@'localhost';
   ```

5. Удалите каталоги `/var/www/html/panel`, `/var/www/html/user_sites`,
   `/var/www/html/backups` — только после проверки бэкапов.

---

## 10. Структура проекта

```text
test/
├── index.php                  # вход: портфолио + редирект админа
├── install.php                # одноразовый установщик (удалить после установки)
├── .htaccess                  # защита Apache и rewrite
├── backend/
│   ├── bootstrap.php          # сессия, CSP, заголовки, конфиг
│   ├── bin/panel-ops          # root-helper для vhost-ов
│   ├── config/                # config.php, config.local.php, install.lock
│   ├── core/                  # Auth, Database, SiteManager, Crypto, Logger
│   └── helpers/functions.php
├── frontend/
│   ├── admin/                 # панель: dashboard, сайты, файлы, БД, пользователи
│   └── mainsite/              # публичное портфолио
└── storage/
    ├── logs/                  # panel.log, php_errors.log
    └── tmp/
```

Пользовательские сайты и бэкапы по умолчанию лежат рядом с панелью:

```text
/var/www/html/user_sites/<username>/sites/<site>/
/var/www/html/backups/<site>_<timestamp>/
```
