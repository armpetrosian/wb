#!/bin/sh
# Подготовка проекта при старте контейнера app:
# .env, зависимости, APP_KEY, миграции. Повторный запуск ничего не ломает.
set -e

cd /var/www/html
rm -f storage/framework/.ready

if [ ! -f .env ]; then
    echo "[entrypoint] .env не найден — создаю из .env.example"
    cp .env.example .env
fi

if [ ! -f vendor/autoload.php ]; then
    echo "[entrypoint] Устанавливаю зависимости composer"
    composer install --no-interaction --prefer-dist
fi

if ! grep -qE '^APP_KEY=.+' .env; then
    echo "[entrypoint] Генерирую APP_KEY"
    php artisan key:generate --force
fi

echo "[entrypoint] Жду MySQL и применяю миграции"
i=0
until php artisan migrate --force; do
    i=$((i + 1))
    if [ "$i" -ge 30 ]; then
        echo "[entrypoint] Не удалось применить миграции" >&2
        exit 1
    fi
    sleep 2
done

# Файлы, созданные в контейнере (от root), отдаём владельцу проекта на хосте,
# а storage делаем доступным на запись и для php-fpm (www-data)
chown --reference=composer.json .env 2>/dev/null || true
chown -R --reference=composer.json vendor storage bootstrap/cache 2>/dev/null || true
chmod -R a+rwX storage bootstrap/cache 2>/dev/null || true

# Флаг готовности для контейнера scheduler
touch storage/framework/.ready

exec "$@"
