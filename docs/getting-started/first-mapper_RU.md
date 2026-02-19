# First mapper (RU)

Цель: получить рабочий маппер и выполнить первый `select`.

## 1) XML (минимальный)
Вариант с assigned id:
`resources/templates/xml/boilerplate-assigned.xml`

Пример структуры:
```
<?xml version="1.0" encoding="UTF-8"?>
<mapper
  xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
  xsi:noNamespaceSchemaLocation="../../resources/xsd/mapper-v1.xsd"
  namespace="App\\User"
  interface="App\\User\\Repository"
  name="User">
  <resultMap id="UserMap" type="App\\User\\User">
    <id property="id" column="id"/>
    <result property="email" column="email"/>
  </resultMap>

  <select id="getById" resultMap="UserMap">
    SELECT id, email FROM users WHERE id = #{id}
  </select>
</mapper>
```

`xsi:noNamespaceSchemaLocation` нужен только для IDE-подсказок и не участвует в runtime-валидации.

## 2) Генерация
```
php bin/archetype codegen --in path/to/user.xml --out var/generated
```

## 3) Использование
Подключите сгенерированные классы, создайте репозиторий/маппер и выполните запрос.

## Дальше
- Спека: `docs/reference/xml-spec-v1.md`
- UoW: `docs/design/uow-design_RU.md`
