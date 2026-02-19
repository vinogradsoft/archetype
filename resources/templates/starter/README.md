# Archetype Starter Template

Minimal project skeleton for bootstrapping a new Archetype-based application.

## Structure
- `composer.json` - minimal dependencies and PSR-4 autoload.
- `src/User/User.php` - example entity.
- `src/User/UserRepository.php` - repository contract.
- `mappers/user.xml` - mapper XML for code generation.

## Quick start
1. Copy this directory to a new project.
2. Run `composer install`.
3. Run codegen:
```
php vendor/bin/archetype codegen --in mappers/user.xml --out var/generated
```

Note:
- `mappers/user.xml` contains `xsi:noNamespaceSchemaLocation` for IDE autocomplete.
- Adjust the path if your project layout differs.
