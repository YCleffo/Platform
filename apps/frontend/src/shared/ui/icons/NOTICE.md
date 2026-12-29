# Локальные изображения значков

Русский · [English](NOTICE.en.md)

Значки Solar Linear, автор **480 Design (Damir Tuarshe)**:
[исходный проект](https://github.com/480-Design/Solar-Icon-Set),
[исходный файл Figma](https://www.figma.com/community/file/1166831539721848736).
Лицензия: [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).

Генератор читает SVG из локальной коллекции `src/shared/Solar icons/` по карте в `scripts/generate-icons.mjs`. При сборке спрайта цвет Solar заменяется на `currentColor`, а символу присваивается имя из карты.

Команда `npm run generate:icons` создаёт `sprite.svg`. Команда `npm run check:icons` проверяет спрайт.
