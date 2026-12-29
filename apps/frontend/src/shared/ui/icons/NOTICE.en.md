# Local icon assets

[Русский](NOTICE.md) · English

Solar Linear icons are by **480 Design (Damir Tuarshe)**, licensed under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). [Source project](https://github.com/480-Design/Solar-Icon-Set) · [Original Figma file](https://www.figma.com/community/file/1166831539721848736)

The generator reads SVG files from the local `src/shared/Solar icons/` collection using the map in `scripts/generate-icons.mjs`. It replaces the source color with `currentColor` and assigns each symbol a name from the map.

`npm run generate:icons` creates `sprite.svg`. `npm run check:icons` verifies the sprite.
