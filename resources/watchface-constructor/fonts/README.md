# Шрифты конструктора циферблатов

Используются в WFF (`res/font`) и в Android-превью (`assets/ctor_fonts`).

Все файлы содержат **латиницу и кириллицу**.

Для каждого семейства — отдельный TTF на каждое начертание (синтетический `weight` поверх Regular давал одинаковый Bold и Black).

| Файл | Вес |
|------|-----|
| `ctor_{family}.ttf` | Regular (400) |
| `ctor_{family}_light.ttf` | Light (300) |
| `ctor_{family}_medium.ttf` | Medium (500) |
| `ctor_{family}_bold.ttf` | Bold (700) |
| `ctor_{family}_black.ttf` | Black (900) / ExtraBold (800) |

## Семейства (id → имя в UI)

| id | UI | Лицензия | Заметки |
|----|-----|----------|---------|
| `roboto` | Roboto | Apache 2.0 | |
| `opensans` | Open Sans | SIL OFL 1.1 | |
| `montserrat` | Montserrat | SIL OFL 1.1 | |
| `manrope` | Manrope | SIL OFL 1.1 | black = ExtraBold 800 |
| `nunito` | Nunito | SIL OFL 1.1 | |
| `raleway` | Raleway | SIL OFL 1.1 | |
| `rubik` | Rubik | SIL OFL 1.1 | |
| `oswald` | Oswald | SIL OFL 1.1 | black = копия bold |
| `comfortaa` | Comfortaa | SIL OFL 1.1 | black = копия bold |
| `orbitron` | Exo 2 | SIL OFL 1.1 | id сохранён для совместимости |
| `unbounded` | Unbounded | SIL OFL 1.1 | |
| `playfair` | Playfair | SIL OFL 1.1 | light = Regular |
| `philosopher` | Philosopher | SIL OFL 1.1 | только Regular/Bold; остальные — копии |
| `dseg` | LCD | SIL OFL 1.1 | **только VIP** — DSEG7 Classic — 7-segment LCD (в основном цифры 0–9) |
| `caveat` | Кисть | SIL OFL 1.1 | **только VIP** — Caveat — рукописный «граффити», кириллица; light/medium = Regular, black = Bold |

`system` в дизайне → `SYNC_TO_DEVICE` + атрибут `weight` (LIGHT/…/BLACK).

В WFF: `Font family="ctor_rubik_bold" weight="NORMAL"` — начертание уже в файле.
