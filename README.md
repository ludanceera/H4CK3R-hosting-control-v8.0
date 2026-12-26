# H4CK3R Panel

Панель управления хостингом на PHP 8 и MySQL/MariaDB. Тёмный интерфейс, публичное
портфолио на главной странице и админка для управления сайтами, файлами, доменами,
базами данных и пользователями.

## Возможности

- dashboard со статистикой сервера и последними действиями;
- создание, переименование и удаление сайтов (удалённые файлы уходят в `backups/`);
- файловый менеджер: загрузка, создание папок, редактирование и удаление файлов;
- дополнительные домены для сайта;
- собственный SSL-сертификат для сайта (вкладка «SSL»: загрузка/замена/удаление полной цепочки и приватного ключа, сертификат подключается в vhost Apache для сайта и его доменов);
- отдельные базы данных и MySQL-пользователи для сайтов;
- управление пользователями панели: роли, лимиты сайтов, блокировка, сброс пароля;
- аналитика сервера: нагрузка, память, диск, процессы;
- CSRF-защита, безопасные сессии, rate limiting логина, шифрование паролей БД;
- автоматическое создание Apache vhost-ов через привилегированный helper.

## Быстрый старт (локально)

Требования: PHP 8.0+ с `pdo_mysql`, `openssl`, `mbstring`, MySQL/MariaDB.

```bash
# из корня проекта
php -S 127.0.0.1:8080 -t test
```

1. Создайте `test/backend/config/install.key` со случайной строкой:

   ```bash
   php -r "echo bin2hex(random_bytes(16));" > test/backend/config/install.key
   ```

   В PowerShell используйте ASCII-кодировку, иначе BOM попадёт в ключ:

   ```powershell
   php -r "echo bin2hex(random_bytes(16));" | Out-File -Encoding ascii `
     -NoNewline test\backend\config\install.key
   ```

2. Откройте `http://127.0.0.1:8080/install.php?key=ВАШ_КЛЮЧ`.
3. Заполните данные БД и создайте администратора.
4. Войдите: `http://127.0.0.1:8080/frontend/admin/login.php`.

Для локального запуска на Windows можно использовать встроенный сервер PHP и
портативную MariaDB; управление Apache/vhost-ами на Windows отключите
(`apache.enabled = false`), иначе сайты получат статус `pending`.

> Внимание: встроенный сервер PHP не читает `.htaccess`, поэтому при запуске
> через `php -S` файлы `backend/config/config.local.php`, логи и резервные копии
> доступны по HTTP. Используйте такой запуск только на `127.0.0.1` и не
> открывайте его во внешнюю сеть — на сервере панель должна работать под Apache.

## Production

Полная инструкция: [DEPLOY.md](DEPLOY.md).

Кратко:

- разместите панель в `/var/www/html/panel` (распакуйте архив от root);
- один раз выполните от root:
  ```bash
  sudo bash /var/www/html/panel/setup.sh
  ```
  скрипт сам выставит права, создаст `/etc/sudoers.d/panel-ops` и на Ubuntu 26.04
  снимет sandbox-ограничения Apache (`sudoers`, `ProtectSystem`, `MemoryDenyWriteExecute`);
- сайты — в `/var/www/html/user_sites`, бэкапы — в `/var/www/html/backups`;
- настройте Apache 2.4 (vhost админки/основного домена), PHP, MariaDB, DNS с wildcard
  `*.example.com` и TLS;
- создайте `backend/config/install.key`, пройдите установщик
  (`https://admin.example.com/install.php?key=...`) — после установки `install.php` удалите;
- при повторной заливке файлов снова выполните `sudo bash /var/www/html/panel/setup.sh`
  (он не трогает `config.local.php` и базы данных).

## Структура

```text
backend/            конфиг, ядро, helper panel-ops
frontend/admin/     интерфейс панели
frontend/mainsite/  публичное портфолио
install.php         одноразовый установщик
storage/logs/       логи панели
```

## Безопасность

Не коммитьте `backend/config/config.local.php`, `install.key`, `install.lock`,
логи, бэкапы и каталоги пользовательских сайтов. Они уже перечислены в `.gitignore`.
После установки удалите `install.php` из webroot и проверьте чек-лист в
[DEPLOY.md](DEPLOY.md#7-безопасность).
