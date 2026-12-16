# Установка и автозагрузка

[Справочник](README.md) · [Первый маппер](../tutorials/getting-started.md)

Для работы библиотеки нужны PHP 8.4 или новее, Composer 2.2 или новее, DOM, cURL и PDO. Установите драйвер для выбранной базы данных. Для учебного приложения достаточно `pdo_sqlite`. В рабочем окружении рекомендуется OPcache.

## Подключение через Composer

Выполняйте команды в каталоге приложения. Когда пакет доступен в вашем Composer-репозитории, установите его обычной командой.

```sh
composer require vinogradsoft/archetype
```

Если у вас есть локальная копия библиотеки, укажите путь к ней. В примере каталоги `archetype/` и каталог приложения лежат рядом. Это нужно только для локального подключения.

```sh
composer config repositories.archetype path ../archetype
composer require vinogradsoft/archetype:@dev
```

Проверьте, что приложение видит консольную команду.

```sh
php vendor/bin/archetype list
```

## Автозагрузка сгенерированных классов

Для приложения с пространством имён `App` добавьте оба каталога в раздел `autoload` файла `composer.json`.

```json
{
  "autoload": {
    "psr-4": {
      "App\\": ["src/", "var/generated/App/"]
    }
  }
}
```

Выполните `composer dump-autoload`. PHP-класс `App\Weather\Station` будет загружаться из `src/Weather/Station.php`, а сгенерированный `App\Weather\WeatherRegistry` — из `var/generated/App/Weather/WeatherRegistry.php`.

## Генерация

Добавьте в приложение интерфейс и XML, как в [примере с метеостанцией](../tutorials/getting-started.md). Из корня приложения выполните

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Для [PHP-атрибутов](attribute-mapping.md) укажите в `--in` каталог с интерфейсами. Явно задавайте `--out`, иначе CLI запишет файлы в `src/` корневого проекта. При сборке с авторитетной картой классов создавайте её после генерации.

## Проверка клона библиотеки

Если вы разрабатываете Archetype, из корня клона выполните

```sh
composer install
php bin/archetype codegen --in tests/fixtures/xml/e2e --out var/generated --dry-run
```

Команда покажет количество файлов, которые создал бы генератор на тестовых входных данных. Для неё не требуется подключение к серверу БД.

См. также [структуру проекта](project-structure.md), [настройку клиентов](configuration.md) и [команды CLI](cli-reference.md).
