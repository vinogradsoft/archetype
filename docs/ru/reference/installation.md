# Установка и автозагрузка

[Справочник](README.md) · [Первый маппер](../tutorials/getting-started.md)

Для работы библиотеки нужны PHP 8.4 или новее, Composer 2.2 или новее, DOM, cURL и PDO. Установите драйвер для выбранной базы данных. Для учебного приложения достаточно `pdo_sqlite`. В рабочем окружении рекомендуется OPcache.

## Подключение через Composer

Откройте каталог приложения с его собственным `composer.json`. Если вы хотите запустить тесты самой ORM, переходите к [проверке клона](#проверка-клона-библиотеки).

### Из локальной копии

Допустим, вы клонировали библиотеку в `archetype/` и создаёте приложение в соседнем каталоге `weather/`. Из `weather/` выполните две команды.

```sh
composer config repositories.archetype path ../archetype
composer require vinogradsoft/archetype:@dev
```

Путь `../archetype` должен указывать на каталог с `composer.json` библиотеки. Если приложение находится в другом месте, измените только путь. В [первом уроке](../tutorials/getting-started.md) есть готовый `composer.json` приложения.

### Из репозитория пакетов

Если ваш Composer-репозиторий уже предоставляет библиотеку, локальная копия не нужна. Выполните в приложении одну команду.

```sh
composer require vinogradsoft/archetype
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

Добавьте в приложение интерфейс и XML, как в [примере с метеостанцией](../tutorials/getting-started.md). В каталоге приложения проверьте контракт и создайте классы.

```sh
php vendor/bin/archetype diagnostics --in mappers --no-sql --strict
php vendor/bin/archetype codegen --in mappers --out var/generated
```

Для [PHP-атрибутов](attribute-mapping.md) укажите в `--in` каталог с интерфейсами. Явно задавайте `--out`, иначе CLI запишет файлы в `src/` корневого проекта. Если используете `--classmap-authoritative`, выполните `composer dump-autoload --classmap-authoritative` после генерации. Иначе Composer не найдёт классы, которые появились после создания карты.

## Проверка клона библиотеки

Для работы над самой библиотекой перейдите в корень клона `archetype/`. Здесь CLI уже лежит в `bin/`, а готовые тестовые маппинги находятся в `tests/fixtures/`.

```sh
composer install
php bin/archetype codegen --in tests/fixtures/xml/e2e --out var/generated --dry-run --list
```

Команда выведет список и количество будущих файлов. Благодаря `--dry-run` она ничего не запишет в каталог вывода. Подключение к базе для этой проверки не требуется.

См. также [структуру проекта](project-structure.md), [настройку клиентов](configuration.md) и [команды CLI](cli-reference.md).
