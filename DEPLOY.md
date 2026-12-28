# H4CK3R Panel — развёртывание на сервере

Панель управления хостингом на PHP 8 + MySQL/MariaDB. Панель открывается на домене админки
(`admin.<домен>`), пользовательские сайты — на своих поддоменах и привязанных доменах.

Документ начинается с подготовки чистого сервера (DNS, Apache, PHP 8.4, MySQL 8, phpMyAdmin,
SSL), затем идёт установка панели, а после — TLS для сайтов, Nginx, обслуживание, безопасность,
диагностика и структура проекта.

Все примеры анонимизированы: замените `example.com`, `admin.example.com`, `pma.example.com`
и `203.0.113.10` на свои значения.

> Панель не является хостингом «из коробки»: она управляет файлами сайтов, базами данных
> и vhost-ами на одном сервере. DNS, TLS-сертификаты, почта и FTP настраиваются отдельно.

---

## 1. Что понадобится

### Сервер

- Linux-сервер с root/sudo (пример в гайде — Ubuntu 24.04; подойдут также Ubuntu 22.04 / Debian 12).
- Статический IP и доступ к DNS-зоне домена.
- 2 ГБ RAM и 10 ГБ диска — минимум для панели и нескольких небольших сайтов.

### Программное обеспечение

| Компонент | Версия | Примечание |
|---|---|---|
| PHP | 8.0+ (рекомендуется 8.2/8.3/8.4) | `pdo`, `pdo_mysql`, `openssl`, `mbstring`, `json`, `session` |
| MySQL / MariaDB | MySQL 5.7+ (в гайде MySQL 8) / MariaDB 10.3+ | InnoDB, utf8mb4 |
| Apache | 2.4 | `mod_rewrite`, `mod_headers`, `mod_ssl` |
| PHP CLI | та же версия | нужен для `backend/bin/panel-ops` |
| openssl (CLI) | — | генерация самоподписанных сертификатов панели и phpMyAdmin |
| sudo | — | только для запуска helper-скрипта от root |

Дополнительно для сайтов пользователей обычно нужны `php-curl`, `php-xml`, `php-zip`,
`php-gd`, `php-intl`.

### Домены, DNS и итоговая схема

Пример ниже использует:

| Что | Где / значение |
|---|---|
| IP сервера | `203.0.113.10` |
| Основной домен | `example.com`, `www.example.com` |
| Домен панели (админки) | `admin.example.com` |
| Домен phpMyAdmin | `pma.example.com` |
| Сайты пользователей | `*.example.com` (например, `demo.example.com`) |
| Каталог панели | `/var/www/html/panel` |
| Каталог phpMyAdmin | `/var/www/html/phpmyadmin` |
| Каталог сайтов | `/var/www/html/user_sites/<логин>/sites/<сайт>` |
| Бэкапы удалённых сайтов | `/var/www/html/backups` |
| Сертификат провайдера (если есть) | `/etc/ssl/certs/example.com.crt` + `/etc/ssl/private/example.com.key` |

Зона поддоменов сайтов определяется из домена админки (`admin.example.com` → `example.com`).
Основной домен к панели не привязан: позже вы привязываете его к нужному сайту во вкладке
«Домены».

Создайте DNS-записи у регистратора:

| Тип | Имя | Значение |
|---|---|---|
| A | `@` (`example.com`) | `203.0.113.10` |
| A | `www` | `203.0.113.10` |
| A | `admin` | `203.0.113.10` |
| A | `pma` | `203.0.113.10` |
| A | `*` (wildcard для сайтов панели) | `203.0.113.10` |

Если есть IPv6 — добавьте соответствующие `AAAA`. Wildcard-запись нужна потому, что каждый
новый сайт получает собственный поддомен.

Проверка с сервера:

```bash
sudo apt update && sudo apt install -y dnsutils
dig +short example.com
dig +short admin.example.com
dig +short demo.example.com    # wildcard
```

Все три команды должны вернуть IP сервера.

---

## 2. Подготовка сервера к установке (Ubuntu 24.04 + Apache 2.4 + PHP 8.4 + MySQL 8 + phpMyAdmin)

Все команды выполняются на сервере от `root` или через `sudo`.

### 2.1. Обновление системы, пакеты и фаервол

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y curl ca-certificates lsb-release apt-transport-https software-properties-common git unzip openssl

sudo ufw allow OpenSSH
sudo ufw allow 'Apache Full'    # 80 и 443
sudo ufw status
```

Если у провайдера есть внешний фаервол — откройте там 80 и 443.

### 2.2. Apache 2.4

```bash
sudo apt install -y apache2
sudo a2enmod rewrite headers ssl
sudo systemctl enable --now apache2
apache2 -v
ss -tlnp | grep -E ':80|:443'
```

### 2.3. PHP 8.4

В Ubuntu 24.04 штатный PHP — 8.3; PHP 8.4 ставится из `packages.sury.org`.

```bash
sudo curl -sSLo /usr/share/keyrings/deb.sury.org-php.gpg https://packages.sury.org/php/apt.gpg
sudo sh -c 'echo "deb [signed-by=/usr/share/keyrings/deb.sury.org-php.gpg] https://packages.sury.org/php/ $(lsb_release -sc) main" > /etc/apt/sources.list.d/php.list'
sudo apt update

sudo apt install -y \
  libapache2-mod-php8.4 php8.4-cli \
  php8.4-mysql php8.4-mbstring php8.4-xml php8.4-curl \
  php8.4-zip php8.4-gd php8.4-intl php8.4-bcmath
```

Переключение с PHP 8.3, если он стоял:

```bash
sudo a2dismod php8.3 2>/dev/null || true
sudo a2enmod php8.4
sudo update-alternatives --set php /usr/bin/php8.4
sudo systemctl restart apache2
```

Проверка:

```bash
php -v
apachectl -M | grep php
php -m | grep -Ei 'pdo_mysql|mysqli|openssl|mbstring|zip|gd|curl|intl'
```

Для панели нужны `pdo_mysql`, `openssl`, `mbstring`, `json`, `session`; PHP CLI той же версии
используется helper-скриптом `panel-ops`. Утилита `openssl` (пакет в 2.1) нужна для генерации
самоподписанных сертификатов панели и phpMyAdmin.

Удалите тестовый файл, если создавали:

```bash
sudo rm -f /var/www/html/info.php
```

### 2.4. MySQL 8 и база данных панели

```bash
sudo apt install -y mysql-server
sudo systemctl enable --now mysql
mysql --version
```

Базовая защита (root на Ubuntu ходит через `auth_socket` — пароль не спрашивается):

```bash
sudo mysql_secure_installation
```

Ответы: validate password — `N` (или `Y`), изменить пароль root — `N`, удалить анонимных — `Y`,
запретить root удалённо — `Y`, удалить test — `Y`, перезагрузить права — `Y`.

Проверка, что MySQL слушает только локально:

```bash
ss -tlnp | grep 3306              # ожидается 127.0.0.1:3306
sudo mysql -e "SELECT user, host, plugin FROM mysql.user WHERE user='root';"
```

База и пользователь панели (можно создать здесь или дать установщику создать самому):

```bash
sudo mysql <<'SQL'
CREATE DATABASE panel_auth CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'panel_user'@'localhost' IDENTIFIED BY 'СложныйПароль_1';
GRANT ALL PRIVILEGES ON panel_auth.* TO 'panel_user'@'localhost';
FLUSH PRIVILEGES;
SQL
```

Если панель будет создавать базы для сайтов — отдельный пользователь:

```bash
sudo mysql <<'SQL'
CREATE USER 'panel_provision'@'localhost' IDENTIFIED BY 'СложныйПароль_2';
GRANT CREATE ON *.* TO 'panel_provision'@'localhost';
GRANT CREATE USER ON *.* TO 'panel_provision'@'localhost';
GRANT ALL PRIVILEGES ON `site\_%`.* TO 'panel_provision'@'localhost' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL
```

`panel_provision` нужен только если в панели включено создание баз данных для сайтов.
Он не должен иметь прав на `panel_auth` или другие системные базы.

Если нужен вход в phpMyAdmin под root — задайте root пароль (сменит `auth_socket` на пароль):

```sql
ALTER USER 'root'@'localhost'
  IDENTIFIED WITH caching_sha2_password BY 'ОченьСложныйПароль_2026!';
FLUSH PRIVILEGES;
```

После этого `sudo mysql` перестанет пускать без пароля (будет `mysql -u root -p`). Вернуть обратно:

```sql
ALTER USER 'root'@'localhost' IDENTIFIED WITH auth_socket;
FLUSH PRIVILEGES;
```

> **MariaDB вместо MySQL.** Установите `mariadb-server`, команды SQL те же (вход — `sudo mariadb`).
> Убедитесь, что MariaDB слушает только localhost: в `/etc/mysql/mariadb.conf.d/50-server.cnf`
> `bind-address = 127.0.0.1`, затем `sudo systemctl restart mariadb`.

### 2.5. phpMyAdmin в `/var/www/html/phpmyadmin`

```bash
sudo apt install -y phpmyadmin
```

В мастере:

- Web server to reconfigure: `apache2`
- Configure database with dbconfig-common: `Yes`
- пароль служебного пользователя `phpmyadmin@localhost` — задайте и запомните.

Пакет ставит файлы в `/usr/share/phpmyadmin`; часть JS/CSS оформлена символическими ссылками.
Копируйте с `-L`, чтобы ссылки заменились реальными файлами (обычный `cp -r` оставит битые
ссылки и даст 403 AH00037):

```bash
sudo rm -rf /var/www/html/phpmyadmin
sudo cp -rL /usr/share/phpmyadmin /var/www/html/phpmyadmin
sudo chown -R www-data:www-data /var/www/html/phpmyadmin
sudo find /var/www/html/phpmyadmin -type d -exec chmod 755 {} +
sudo find /var/www/html/phpmyadmin -type f -exec chmod 644 {} +
sudo systemctl reload apache2
find /var/www/html/phpmyadmin -type l | wc -l     # должно быть 0
```

Панель ищет копию phpMyAdmin именно в `/var/www/html/phpmyadmin` (также проверяются `pma`,
`phpMyAdmin`, `phpmyadmin5` и папки с `config.inc.php`/`libraries/classes`).

### 2.6. SSL-сертификат до установки панели

**Вариант с доверенным сертификатом провайдера.** Для панели, phpMyAdmin и поддоменов сайтов
подойдёт wildcard-сертификат `*.example.com` (+ `example.com`). Нужны два файла:

- сертификат (полная цепочка, например `example.com.crt` или `fullchain.crt`);
- приватный ключ (`example.com.key`).

**Как загрузить файлы сертификата на сервер с ПК (Windows).**

1. Откройте **PowerShell на своём ПК** (не консоль сервера) и скопируйте файлы во временную
   папку сервера `/tmp`:

   ```powershell
   scp "C:\Users\ВашПользователь\Downloads\example.com.crt" `
       "C:\Users\ВашПользователь\Downloads\example.com.key" `
       root@203.0.113.10:/tmp/
   ```

   Если SSH-порт не 22 — добавьте `-P 2222`. Подойдёт и WinSCP/FileZilla (протокол SFTP,
   порт 22, пользователь `root`): перетащите файлы в `/tmp`.

2. На сервере переместите файлы в системные каталоги и задайте права:

   ```bash
   sudo mkdir -p /etc/ssl/private
   sudo mv /tmp/example.com.crt /etc/ssl/certs/example.com.crt
   sudo mv /tmp/example.com.key /etc/ssl/private/example.com.key
   sudo chown root:root /etc/ssl/certs/example.com.crt /etc/ssl/private/example.com.key
   sudo chmod 644 /etc/ssl/certs/example.com.crt
   sudo chmod 600 /etc/ssl/private/example.com.key
   ```

   Если цепочка отдельным файлом (`ca-bundle.crt`), сначала загрузите и его в `/tmp`, затем
   склейте: `cat /tmp/example.com.crt /tmp/ca-bundle.crt | sudo tee /etc/ssl/certs/example.com.crt > /dev/null`.

3. Проверьте, что сертификат и ключ соответствуют друг другу:

   ```bash
   # хеши сертификата и ключа должны совпасть
   openssl x509 -noout -modulus -in /etc/ssl/certs/example.com.crt | openssl md5
   openssl rsa  -noout -modulus -in /etc/ssl/private/example.com.key | openssl md5
   openssl x509 -in /etc/ssl/certs/example.com.crt -noout -subject -issuer -dates -ext subjectAltName
   ```

   В `subjectAltName` должны быть `*.example.com` и `example.com` (для wildcard-сертификата).

Если ключ был с паролем — расшифруйте его на сервере перед использованием:
`sudo openssl pkey -in /etc/ssl/private/example.com.key -out /etc/ssl/private/example.com.key.dec`
и подставьте `example.com.key.dec` в конфиг/переименуйте.

**Если доверенного сертификата нет** — ничего не кладите: при установке панель сама сгенерирует
самоподписанный сертификат для доменов панели и phpMyAdmin (SAN: `admin.example.com`,
`www.admin.example.com`, `pma.example.com`, `www.pma.example.com`) в
`/var/www/html/panel/storage/certs/panel-selfsigned/` и включит HTTPS в `panel.conf` и `pma.conf`.
Браузер покажет предупреждение — позже положите доверенный сертификат по путям выше и выполните
`sudo /var/www/html/panel/backend/bin/panel-ops panel-vhosts-install`.

> Сертификат только на `example.com` (без wildcard) не покроет `admin.example.com` и
> `pma.example.com` — для них будет создан самоподписанный, а для сайтов можно загрузить
> свой сертификат во вкладке «SSL» панели.

**Создание Apache-конфига (vhost) для домена панели с этим SSL-сертификатом (вручную).**
Если хотите, чтобы домен админки сразу открывался по HTTPS с загруженным сертификатом,
создайте `/etc/apache2/sites-available/panel.conf` (DocumentRoot появится после клонирования
панели в разделе 3.1):

```apache
<VirtualHost *:80>
    ServerName admin.example.com
    Redirect permanent / https://admin.example.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName admin.example.com
    ServerAlias www.admin.example.com

    DocumentRoot /var/www/html/panel
    DirectoryIndex index.php

    SSLEngine on
    SSLCertificateFile      /etc/ssl/certs/example.com.crt
    SSLCertificateKeyFile   /etc/ssl/private/example.com.key
    SSLProtocol all -SSLv3 -TLSv1 -TLSv1.1

    <Directory /var/www/html/panel>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/panel-ssl-error.log
    CustomLog ${APACHE_LOG_DIR}/panel-ssl-access.log combined
</VirtualHost>
```

Включите конфиг:

```bash
sudo tee /etc/apache2/sites-available/panel.conf > /dev/null <<'EOF'
<VirtualHost *:80>
    ServerName admin.example.com
    Redirect permanent / https://admin.example.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName admin.example.com
    ServerAlias www.admin.example.com

    DocumentRoot /var/www/html/panel
    DirectoryIndex index.php

    SSLEngine on
    SSLCertificateFile      /etc/ssl/certs/example.com.crt
    SSLCertificateKeyFile   /etc/ssl/private/example.com.key
    SSLProtocol all -SSLv3 -TLSv1 -TLSv1.1

    <Directory /var/www/html/panel>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/panel-ssl-error.log
    CustomLog ${APACHE_LOG_DIR}/panel-ssl-access.log combined
</VirtualHost>
EOF
sudo a2ensite panel.conf
sudo apachectl configtest
sudo systemctl reload apache2
```

Для phpMyAdmin аналогично создайте `/etc/apache2/sites-available/pma.conf` с
`ServerName pma.example.com` и `DocumentRoot /var/www/html/phpmyadmin` — либо поручите создание
`panel.conf` и `pma.conf` установщику панели (раздел 3.6), который возьмёт этот же сертификат
автоматически.

---

## 3. Установка панели H4CK3R

### 3.1. Код панели

```bash
sudo rm -rf /var/www/html/panel
sudo git clone <URL-репозитория-панели> /var/www/html/panel
sudo rm -rf /var/www/html/panel/.git     # .git не должен быть доступен по HTTP
ls -la /var/www/html/panel
```

Должны быть `.htaccess`, `index.php`, `install.php`, `setup.sh`, `backend/`, `frontend/`,
`README.md`, `DEPLOY.md`. Если git недоступен, распакуйте архив панели в `/var/www/html/panel`
(без верхней папки) или используйте `tar`/`unzip`.

### 3.2. Каталоги и права

```bash
sudo mkdir -p /var/www/html/user_sites /var/www/html/backups
sudo chown -R www-data:www-data /var/www/html/user_sites /var/www/html/backups
sudo chmod 750 /var/www/html/user_sites /var/www/html/backups

sudo chown -R root:www-data /var/www/html/panel
sudo find /var/www/html/panel -type d -exec chmod 755 {} \;
sudo find /var/www/html/panel -type f -exec chmod 644 {} \;

sudo mkdir -p /var/www/html/panel/storage/logs /var/www/html/panel/storage/tmp /var/www/html/panel/storage/certs
sudo chown -R www-data:www-data /var/www/html/panel/backend/config /var/www/html/panel/storage
sudo chmod 750 /var/www/html/panel/backend/config /var/www/html/panel/storage
sudo chmod 750 /var/www/html/panel/storage/logs /var/www/html/panel/storage/tmp /var/www/html/panel/storage/certs
```

Сертификаты сайтов загружаются в панели на вкладке «SSL» настроек сайта и хранятся
в `/var/www/html/panel/storage/certs/<site>/` (`fullchain.pem`, `privkey.pem`).
`panel-ops` под root читает их и добавляет в vhost блок `*:443`. Каталог закрыт от
веб-доступа правилом `.htaccess`; если используете Nginx — закройте `/storage` и
`/backend` в конфиге (см. раздел 6).

### 3.3. Разрешить `.htaccess` (критично)

`.htaccess` панели закрывает `backend/`, `storage/`, `logs/`, `backups/`, `.log`, `.key`,
`config.local.php` и делает rewrite. При `AllowOverride None` (дефолт Ubuntu) он игнорируется,
и конфиг с паролями БД будет доступен из веба.

```bash
sudo tee /etc/apache2/conf-available/panel.conf > /dev/null <<'EOF'
<Directory /var/www/html/panel>
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
EOF
sudo a2enconf panel
sudo apachectl configtest
sudo systemctl reload apache2
```

### 3.4. `setup.sh`, sudoers и helper `panel-ops`

Скрипт от root настраивает права, sudoers для `panel-ops` (разрешает `www-data` без пароля
запускать `backend/bin/panel-ops`, который управляет vhost-ами Apache), hardening Apache и
systemd drop-in. Сначала посмотрите:

```bash
less /var/www/html/panel/setup.sh
less /var/www/html/panel/backend/bin/panel-ops
```

Затем запустите:

```bash
sudo bash /var/www/html/panel/setup.sh
```

Скрипт идемпотентен: его можно запускать повторно после обновления файлов — он не
трогает `config.local.php` и базы данных.

Проверка helper-а:

```bash
sudo -u www-data sudo -n /var/www/html/panel/backend/bin/panel-ops reload
# ожидается: OK
```

Что именно делает `setup.sh` (можно настроить вручную):

```bash
sudo chown root:root /var/www/html/panel/backend/bin/panel-ops
sudo chmod 0750 /var/www/html/panel/backend/bin/panel-ops

sudo tee /etc/sudoers.d/panel-ops >/dev/null <<'EOF'
www-data ALL=(root) NOPASSWD: /var/www/html/panel/backend/bin/panel-ops *
EOF

sudo chmod 0440 /etc/sudoers.d/panel-ops
sudo visudo -cf /etc/sudoers.d/panel-ops
```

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
> После этого проверка `sudo -u www-data sudo -n ... reload` должна выводить `OK`.
> Панель автоматически предпочитает classic sudo `/usr/bin/sudo.ws`, если он установлен;
> путь можно задать явно в `config.local.php`: `'apache' => ['sudo_path' => '/usr/bin/sudo.ws']`.

Важно:

- путь в sudoers должен совпадать с реальным путём helper-скрипта;
- `panel-ops` и его родительские каталоги не должны быть доступны на запись `www-data`;
- не добавляйте в sudoers `php`, `a2ensite`, `systemctl` или `apachectl` — только helper.

### 3.5. Vhost для установщика

Если в разделе 2.6 вы уже создали `panel.conf` с HTTPS — этот шаг можно пропустить.

Иначе: `setup.sh` заменяет `000-default.conf` на catch-all редирект HTTP→HTTPS, поэтому для входа
в установщик до его запуска создайте минимальный HTTP-vhost для домена админки. После установки
установщик сам заменит его на полноценный `panel.conf` с HTTPS:

```bash
sudo tee /etc/apache2/sites-available/panel.conf > /dev/null <<'EOF'
<VirtualHost *:80>
    ServerName admin.example.com
    DocumentRoot /var/www/html/panel
    <Directory /var/www/html/panel>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
EOF
sudo a2ensite panel.conf
sudo apachectl configtest
sudo systemctl reload apache2
```

Если ранее был включён дефолтный сайт `000-default.conf` — его можно отключить
(`sudo a2dissite 000-default.conf`).

### 3.6. Ключ установщика и прохождение установщика

1. Сгенерируйте одноразовый ключ и запишите его в файл (владелец — `www-data`):

   ```bash
   KEY=$(php -r "echo bin2hex(random_bytes(16));")
   echo "Ключ: $KEY"
   echo "$KEY" | sudo -u www-data tee /var/www/html/panel/backend/config/install.key >/dev/null
   sudo chmod 640 /var/www/html/panel/backend/config/install.key
   ```

2. Откройте в браузере (если `panel.conf` с HTTPS уже создан в разделе 2.6 — используйте
   `https://`, иначе `http://`):

   ```text
   http://admin.example.com/install.php?key=ВАШ_КЛЮЧ
   ```

3. Заполните форму:

   - хост `localhost` (или `127.0.0.1`), порт `3306`, БД `panel_auth`, пользователь `panel_user`
     и его пароль (или снимите галочку «создать автоматически», если создали вручную);
   - при необходимости — `panel_provision` для создания БД сайтов;
   - домен админки: `admin.example.com` (из него выводится зона поддоменов сайтов `example.com`);
   - phpMyAdmin: `pma.example.com`;
   - каталоги: `/var/www/html/user_sites` и `/var/www/html/backups`;
   - галочка «Управлять Apache» — после успешного `setup.sh`;
   - логин и пароль администратора (минимум 10 символов).

4. После установки установщик сам:

   - фиксирует права на `backend/config`;
   - создаёт `panel.conf` (заменяет временный vhost на HTTP + HTTPS с сертификатом) и `pma.conf`
     (phpMyAdmin, HTTP + HTTPS) — с доверенным сертификатом из раздела 2.6 или с автоматически
     сгенерированным самоподписанным;
   - перезагружает Apache. Результат показывается на финальном экране установщика.

   Пересоздать vhost'ы панели и phpMyAdmin вручную:

   ```bash
   sudo /var/www/html/panel/backend/bin/panel-ops panel-vhosts-install
   ```

   Если helper пишет «panel: vhost уже настроен в …» — значит `ServerName` этого домена уже есть
   в другом конфиге Apache; уберите дубль или оставьте существующий vhost.

### 3.7. Закройте установщик и зафиксируйте права

```bash
sudo rm -f /var/www/html/panel/install.php /var/www/html/panel/backend/config/install.key
sudo chown root:www-data /var/www/html/panel/backend/config \
  /var/www/html/panel/backend/config/config.php \
  /var/www/html/panel/backend/config/config.local.php \
  /var/www/html/panel/backend/config/install.lock
sudo chmod 750 /var/www/html/panel/backend/config
sudo chmod 640 /var/www/html/panel/backend/config/config.local.php \
  /var/www/html/panel/backend/config/install.lock
```

`install.lock` удалять не нужно: он блокирует повторный запуск установщика. Если установщик
понадобится снова, временно верните `backend/config` владельца `www-data`, восстановите
`install.php` из резервной копии и повторите процедуру.

Вход в панель:

```text
https://admin.example.com/
```

или `https://admin.example.com/frontend/admin/login.php`.

### 3.8. Проверка после установки

```bash
apache2 -v
php -v
mysql -V
systemctl status apache2 mysql --no-pager
ss -tlnp | grep -E ':80|:443|:3306'
apachectl -S
```

Проверьте в браузере / с ПК:

1. `https://admin.example.com/` — вход в панель; сертификат зелёный (если использовали
   доверенный) либо предупреждение самоподписанного.
2. `https://pma.example.com/` — форма входа phpMyAdmin.
3. Dashboard открывается, графики и часы работают.
4. Создайте тестовый сайт `demo` → файлы появятся в
   `/var/www/html/user_sites/<admin>/sites/demo/`, vhost — в
   `/etc/apache2/sites-available/demo.conf`; откройте `https://demo.example.com`.
5. Загрузите файл в сайт через файловый менеджер (мультивыбор или drag-and-drop).
6. Создайте и удалите тестовую БД; при удалении сайта каталог переедет в
   `/var/www/html/backups/`.
7. `tail -n 30 /var/www/html/panel/storage/logs/panel.log` — без ошибок.

### 3.9. Основной домен и сайты панели

- Панель работает только на домене админки (`admin.example.com`); на остальных хостах корень
  панели перенаправляет на него.
- Создайте сайт в панели (например, `demo`) → он получит поддомен `demo.example.com` и папку
  `/var/www/html/user_sites/<логин>/sites/demo`.
- Чтобы привязать основной домен `example.com` (или любой другой) к сайту: откройте сайт →
  вкладка «Домены» → добавьте `example.com` и при необходимости `www.example.com`. Панель создаст
  отдельный vhost с `DocumentRoot` на папку сайта (с алиасом `www`); домены `admin.example.com` и
  `pma.example.com` к сайтам привязать нельзя.
- Пользовательские сайты получают HTTPS из общего сертификата/wildcard или из сертификата,
  загруженного во вкладке «SSL» сайта.

---

## 4. Настройка PHP

Панель загружает файлы до 64 МБ, поэтому лимиты PHP должны быть выше.

Для `mod_php` это уже задано в `.htaccess` панели. Для PHP-FPM установите и настройте:

```bash
sudo apt install -y php8.4-fpm libapache2-mod-fcgid
sudo a2enmod proxy_fcgi setenvif
sudo a2enconf php8.4-fpm
```

Создайте `/etc/php/8.4/fpm/conf.d/99-panel.ini`:

```ini
upload_max_filesize = 100M
post_max_size = 100M
max_execution_time = 300
memory_limit = 256M
```

```bash
sudo systemctl restart php8.4-fpm
sudo systemctl reload apache2
```

Для сайтов пользователей можно использовать отдельный pool PHP-FPM, но это выходит
за рамки панели. Не включайте `open_basedir` для самой панели: ей нужен доступ к
`user_sites` и `backups`. Не отключайте `exec`/`shell_exec` — на них построен helper.

---

## 5. TLS и DNS для сайтов

### 5.1. Wildcard-сертификат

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

### 5.2. Если wildcard-сертификата нет

Поставьте `'ssl' => false` в секции `apache` — сайты будут создаваться только с HTTP.
При `ssl => true` и пустых `cert_path`/`key_path` helper ищет wildcard-сертификат сам
(`/etc/ssl/certs/<зона>.crt` + `/etc/ssl/private/<зона>.key`, Let's Encrypt); если не находит,
vhost'ы сайтов создаются без HTTPS-блока, а для панели и phpMyAdmin генерируется
самоподписанный сертификат.

### 5.3. HTTPS для панели и phpMyAdmin

Установщик и `panel-ops panel-vhosts-install` добавляют HTTPS в `panel.conf` и `pma.conf`
автоматически: берут сертификат из `apache.cert_path/key_path` или из типовых путей,
а при их отсутствии создают самоподписанный для доменов панели и phpMyAdmin
(`storage/certs/panel-selfsigned/fullchain.pem` и `privkey.pem`).

Чтобы использовать доверенный сертификат провайдера (например, wildcard `*.example.com`),
положите полную цепочку в `/etc/ssl/certs/example.com.crt` и ключ в
`/etc/ssl/private/example.com.key` (или укажите эти пути в `apache.cert_path`/`apache.key_path`
в `config.local.php`), затем перезапустите:

```bash
sudo /var/www/html/panel/backend/bin/panel-ops panel-vhosts-install
```

После проверки HTTPS можно включить HSTS:

```apache
Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
```

Не включайте HSTS до того, как убедились, что все поддомены работают по HTTPS.

---

## 6. Nginx (альтернатива Apache)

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
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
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
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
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

## 7. Обслуживание

### 7.1. Логи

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

### 7.2. Резервное копирование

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

### 7.3. Обновления

```bash
sudo apt update
sudo apt upgrade
sudo systemctl restart apache2 php8.4-fpm mysql
```

(Для MariaDB — `mariadb` вместо `mysql`; если PHP-FPM не используется, сервис `php8.4-fpm`
можно не указывать.)

Перед обновлением панели:

1. Сделайте бэкап `panel_auth`, `user_sites` и `config.local.php`.
2. Скопируйте новые файлы, не перезаписывая `config.local.php`, `install.lock`,
   `storage/logs` и пользовательские сайты.
3. Выполните `sudo bash /var/www/html/panel/setup.sh` (идемпотентен) и при необходимости
   `sudo /var/www/html/panel/backend/bin/panel-ops panel-vhosts-install`.
4. Проверьте `https://admin.example.com/` и создание/удаление тестового сайта.

---

## 8. Безопасность

- [ ] Панель доступна только по HTTPS; HTTP перенаправляется на HTTPS.
- [ ] `install.php` удалён после установки, `install.key` удалён.
- [ ] `config.local.php` имеет права `0640`, принадлежит root, не попадает в git и не отдаётся Apache.
- [ ] Каталог `backend/config` после установки не доступен `www-data` на запись.
- [ ] `backend/`, `storage/`, `logs/`, `backups/` закрыты правилами веб-сервера.
- [ ] `panel-ops` принадлежит root, `0750`, в sudoers только точный путь.
- [ ] У `panel_user` нет прав на другие базы; `panel_provision` ограничен `site\_%`.
- [ ] MySQL слушает `127.0.0.1`, наружу открыты только 80/443 и SSH.
- [ ] SSH: ключи вместо паролей, root-логин ограничен, fail2ban/UFW настроены.
- [ ] Регулярно обновляются PHP, Apache/Nginx, MySQL/MariaDB и панель.
- [ ] Настроены бэкапы и проверено восстановление.
- [ ] Логи панели и веб-сервера просматриваются, есть ротация.
- [ ] Пользователи панели получают минимальные лимиты сайтов и не имеют root-доступа.
- [ ] phpMyAdmin ограничен по IP (по желанию): в конфиге Apache для `/var/www/html/phpmyadmin`
      замените `Require all granted` на `Require ip 127.0.0.1 ВАШ_IP`.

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

## 9. Диагностика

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
  `config.local.php must not be owned by www-data`, выполните команды из раздела 3.7:
  после установки конфиг должен принадлежать root.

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

### Типичные проблемы и решения

| Симптом | Причина | Решение |
|---|---|---|
| phpMyAdmin: только логотип, в консоли 403 на `jquery.min.js` | Папка скопирована с симлинками (`cp -r`), ошибка AH00037 в `error.log` | Перекопировать с `cp -rL` (раздел 2.5) |
| `ERR_SSL_PROTOCOL_ERROR` | Apache не слушает 443 / нет `mod_ssl` / DNS не на IP / порт закрыт | `ss -tlnp \| grep :443`, `apachectl -M \| grep ssl`, `dig +short example.com`, открыть 443 в фаерволе |
| 403 на `README.md`/`backend/...` не срабатывает (файлы открываются) | `AllowOverride None` — `.htaccess` игнорируется | Раздел 3.3: `<Directory /var/www/html/panel>` с `AllowOverride All` |
| `panel-vhosts-install` пишет «vhost уже настроен в …» | `ServerName` домена уже есть в другом конфиге (например, старом объединённом) | Убрать дубль из старого файла или оставить его |
| Браузер ругается на сертификат `admin.example.com` | Нет доверенного wildcard-сертификата, используется самоподписанный | Положить wildcard-сертификат в `/etc/ssl/certs/example.com.crt` + ключ в `/etc/ssl/private/example.com.key` и выполнить `panel-ops panel-vhosts-install` |
| `PHP Warning pcre_match(): Allocation of JIT memory failed` | PCRE JIT в PHP 8.4 в виртуализации | Не критично; `sudo sed -i 's/^;*pcre.jit *=.*/pcre.jit=0/' /etc/php/8.4/apache2/php.ini && sudo systemctl restart apache2` |
| `mysql: Access denied for user 'root'@'localhost'` | root переведён на пароль (или наоборот) | `sudo mysql` при `auth_socket`; после смены на пароль — `mysql -u root -p` |
| `scp: C:Users... command not found` | Команда Windows запущена на сервере | Запускать `scp` в PowerShell на ПК, не на сервере |

---

## 10. Удаление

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

## 11. Структура проекта

```text
test/
├── index.php                  # корень: вход в панель на домене админки, редирект на него
├── install.php                # одноразовый установщик (удалить после установки)
├── .htaccess                  # защита Apache и rewrite
├── backend/
│   ├── bootstrap.php          # сессия, CSP, заголовки, конфиг
│   ├── bin/panel-ops          # root-helper для vhost-ов
│   ├── config/                # config.php, config.local.php, install.lock
│   ├── core/                  # Auth, Database, SiteManager, Crypto, Logger
│   └── helpers/functions.php
├── frontend/
│   └── admin/                 # панель: dashboard, сайты, файлы, БД, пользователи
└── storage/
    ├── logs/                  # panel.log, php_errors.log
    └── tmp/
```

Пользовательские сайты и бэкапы по умолчанию лежат рядом с панелью:

```text
/var/www/html/user_sites/<username>/sites/<site>/
/var/www/html/backups/<site>_<timestamp>/
```
