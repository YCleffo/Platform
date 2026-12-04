# Локальные изображения значков

Значки Solar Linear, автор **480 Design**:
[исходный проект](https://github.com/480-Design/Solar-Icon-Set),
[исходный файл Figma](https://www.figma.com/community/file/1166831539721848736).
Лицензия: [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).

Генератор читает выбранные SVG из локальной коллекции `src/shared/Solar icons/` по карте в `scripts/generate-icons.mjs`. При сборке спрайта цвет Solar заменяется на `currentColor`, а символу присваивается имя из карты.
`spinner.svg`, `calendar.svg` и `clock.svg` созданы для приложения и не относятся к Solar.

`svg/` содержит ранее подключённые и собственные SVG. Команда `npm run generate:icons` объединяет их с выбранными файлами из пака в `sprite.svg`. Команда `npm run check:icons` проверяет спрайт.
