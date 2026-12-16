# Набор инструментов для замера производительности компиляторов SCSS и Sass

![PHP](https://img.shields.io/badge/PHP-^8.3-blue.svg?style=flat)
[![Покрытие тестами](https://coveralls.io/repos/github/dragomano/scss-benchmark-utils/badge.svg?branch=main)](https://coveralls.io/github/dragomano/scss-benchmark-utils?branch=main)

[English](README.md)

---

## Установка

Требуется PHP 8.3 или новее в пределах ветки PHP 8.x.

```bash
composer require bugo/scss-benchmark-utils
```

## Примеры использования

### OsDetector

Определяет название и версию операционной системы.

```php
<?php

use Bugo\BenchmarkUtils\OsDetector;

$os = OsDetector::detect();
// Windows: "Windows 11 24H2 (Build 26100.2033)"
// Linux: "Linux 5.15.0-generic"
// macOS: "Darwin 23.0.0"
```

Если команда определения версии Windows недоступна, завершается с ошибкой
или возвращает нераспознаваемую версию, `OsDetector` берёт название и версию
системы из `php_uname()`.

### ScssGenerator

Генерирует сложный SCSS для замеров производительности компиляторов.

Примеры рассчитаны на современные реализации Sass и используют синтаксис CSS Color 4.
Среди них `hwb()`, `lab()`, `lch()`, `oklab()`, `oklch()` и `color()` с цветовыми
пространствами `srgb`, `display-p3`, `rec2020` и `xyz`.

```php
<?php

use Bugo\BenchmarkUtils\ScssGenerator;

// Генерация с параметрами по умолчанию (100 классов, 3 уровня вложенности)
$scss = ScssGenerator::generate();

// Генерация с заданными параметрами
$scss = ScssGenerator::generate(
    numClasses: 500, // Количество классов
    nestedLevels: 5  // Глубина вложенности
);

// Сохранение файла для замеров
file_put_contents('benchmark.scss', $scss);
```

`generate()` использует совместимый профиль с глобальными функциями Sass,
которые поддерживает scssphp 2.1. Для компиляторов с поддержкой модулей Sass,
например Dart Sass, используйте `generateModern()`. Оба метода принимают
количество классов и глубину вложенности.

```php
$scss = ScssGenerator::generateModern(numClasses: 100, nestedLevels: 3);
```

### BenchmarkRunner

Установите пакет и scssphp 2.1 в каталоге проекта. Для scssphp требуются
расширения PHP `ctype` и `mbstring`.

```bash
composer require bugo/scss-benchmark-utils "scssphp/scssphp:2.1.*"
```

Сохраните этот пример как `benchmark.php` рядом с `composer.json`.

```php
<?php

declare(strict_types=1);

use Bugo\BenchmarkUtils\BenchmarkRunner;
use Bugo\BenchmarkUtils\CompilationResult;
use Bugo\BenchmarkUtils\CompilerAdapterInterface;
use Bugo\BenchmarkUtils\ReportGenerator;
use Bugo\BenchmarkUtils\ScssGenerator;
use ScssPhp\ScssPhp\Compiler as ScssCompiler;
use ScssPhp\ScssPhp\OutputStyle;

require __DIR__ . '/vendor/autoload.php';

$sourceFile = __DIR__ . '/generated.scss';
$reportFile = __DIR__ . '/benchmark.md';

if (! is_file($sourceFile)) {
    $scss = ScssGenerator::generate(numClasses: 25, nestedLevels: 2);

    if (file_put_contents($sourceFile, $scss, LOCK_EX) !== strlen($scss)) {
        throw new RuntimeException("Could not write $sourceFile");
    }
}

if (! is_file($reportFile)) {
    $template = implode(PHP_EOL, [
        '# SCSS benchmark',
        '',
        '- **OS**: N/A',
        '- **PHP version**: N/A',
        '',
        ReportGenerator::formatTable([]),
    ]);

    if (file_put_contents($reportFile, $template, LOCK_EX) !== strlen($template)) {
        throw new RuntimeException("Could not write $reportFile");
    }
}

$runner = (new BenchmarkRunner())
    ->setSourceFile($sourceFile)
    ->setRuns(10)
    ->setWarmupRuns(2)
    ->setOutputDir(__DIR__)
    ->addCompiler('scssphp/scssphp', function (): CompilerAdapterInterface {
        $compiler = new ScssCompiler();
        $compiler->setOutputStyle(OutputStyle::COMPRESSED);

        return new class ($compiler) implements CompilerAdapterInterface {
            public function __construct(private readonly ScssCompiler $compiler) {}

            public function warmup(?string $code, ?string $sourceFile): void
            {
                $this->compile($code, $sourceFile, includeSourceMap: false);
            }

            public function compile(?string $code, ?string $sourceFile, bool $includeSourceMap = true): CompilationResult
            {
                $result = $sourceFile !== null
                    ? $this->compiler->compileFile($sourceFile)
                    : $this->compiler->compileString($code ?? '');

                return new CompilationResult(
                    $result->getCss(),
                    $includeSourceMap ? $result->getSourceMap() : null,
                );
            }
        };
    });

$results = $runner->run();

echo ReportGenerator::formatTable($results);

ReportGenerator::updateMarkdownFile($reportFile, $results);
```

Запустите скрипт из каталога проекта.

```bash
php benchmark.php
```

Скрипт сохраняет `result-scssphp-scssphp.css` рядом с `benchmark.php`. При
первом запуске он также создаёт `generated.scss` и `benchmark.md`. При следующих
запусках он использует тот же SCSS-файл и обновляет отчёт.

`updateMarkdownFile()` заменяет первую таблицу замеров компиляторов в
существующем Markdown-отчёте и обновляет сведения об ОС и версии PHP над ней.
Остальной текст, в том числе следующие таблицы и примечания, сохраняется.

Фабрика компилятора должна возвращать реализацию `CompilerAdapterInterface`.
Для компиляторов с собственными методами `compileString()` и `compileFile()`
доступен устаревший адаптер совместимости. Эти методы должны возвращать строку
CSS, в том числе пустую, или объект с `getCss(): string` и необязательным
`getSourceMap(): ?string`. Другие значения приводят к ошибке компилятора в отчёте.

В `setRuns()` укажите хотя бы один замер. Методы `setWarmupRuns()` и
`setTrimCount()` принимают ноль. Если передать недопустимое значение, метод
выбросит `InvalidArgumentException`. После отсечения крайних значений в каждой
завершённой серии остаётся хотя бы один замер.

#### Выбор режима замеров

- **Warm** используется по умолчанию. `setMode(BenchmarkMode::Warm)` создаёт
  один экземпляр компилятора на серию и прогревает его перед замерами. Каждый
  замер охватывает одну компиляцию.
- **Cold** задаётся через `setMode(BenchmarkMode::Cold)`. Каждый замер включает
  создание экземпляра, компиляцию и освобождение экземпляра. Для прогрева
  создаются отдельные экземпляры вне таймера. В этом режиме фабрика должна
  возвращать новый экземпляр при каждом вызове.

Для выбора режима импортируйте `Bugo\BenchmarkUtils\BenchmarkMode`. Адаптеры,
которые управляют ресурсами, могут реализовать
`CloseableCompilerAdapterInterface`. При освобождении такого адаптера
`BenchmarkRunner` вызывает `close()`, в том числе после сбоя при прогреве
или компиляции.

Режим определяет, будет ли повторно использован экземпляр компилятора. При
сравнении скорости компиляции настраивайте кеш готового CSS отдельно.

#### Замеры с картами исходников

По умолчанию `BenchmarkRunner` запрашивает компиляцию без карт исходников.
Вызовите `setSourceMaps(true)` для отдельной серии с картами. Настройте один
и тот же режим в фабриках всех компиляторов, включая прогрев. Для компиляторов
с устаревшим API фабрика задаёт генерацию карты, а настройка
`BenchmarkRunner` управляет извлечением карты из результата.

В режиме с картами в отчёте появляется столбец **Source map**. Когда компилятор
возвращает карты, `BenchmarkRunner` сохраняет CSS и карту последнего замера
после остановки таймера. Если компилятор сам записывает карту при вызове,
зарегистрируйте его через `addCompiler($name, $factory, writesSourceMap: true)`.
Время этой записи входит в замер. За файл карты отвечает компилятор.

Если хотя бы в одном замере серии компилятор не сформировал карту, его время
в режиме с картами отображается как `N/A`. При сохранении CSS без новой карты
`BenchmarkRunner` удаляет старую карту, которой управляет, после успешной замены
CSS. При ошибке замены он сохраняет прежний CSS и восстанавливает его карту.
Чтобы хранить файлы обеих серий, задайте для них разные выходные каталоги.
Если восстановить карту не удаётся, ошибка содержит путь к сохранённой копии.

#### Сохранение результатов и стабильность CSS

По умолчанию `BenchmarkRunner` сохраняет итоговый CSS и карту, которую вернул
компилятор. Вызовите `setSaveArtifacts(false)`, чтобы отключить запись файлов
и очистку старых карт со стороны `BenchmarkRunner`. Размер CSS вычисляется
по возвращённой строке при любой настройке сохранения. Адаптер может записывать
собственные файлы во время компиляции.

При включённом сохранении результатов имена компиляторов должны давать разные
выходные пути. В именах файлов символ `/` заменяется на `-`, поэтому `acme/tool`
и `acme-tool` дают один путь. При совпадении `BenchmarkRunner` выбрасывает
`InvalidArgumentException` до создания компиляторов. В ошибке указаны оба имени
и общий путь. В Windows пути Unicode сравниваются без учёта регистра.

Включите `setVerifyCssStability(true)`, чтобы проверить, что каждый измеренный
вызов одного компилятора возвращает побайтово одинаковый CSS. Хеши SHA-256
сравниваются после остановки таймера. Прогрев в проверку не входит. При первом
расхождении серия завершается с ошибкой. Выполненные замеры остаются в подробном
результате, а файлы серии не сохраняются. Серии проверяются по отдельности для
каждого компилятора. Содержимое карт может отличаться от замера к замеру.
Проверка стабильности по умолчанию отключена.

#### Подробная статистика замеров

Вызовите `runDetailed()` у настроенного `BenchmarkRunner`, чтобы получить
отдельные замеры и сводную статистику по каждому компилятору.

```php
$results = $runner->runDetailed();
echo ReportGenerator::formatTable($results);
```

- `time` содержит среднее время в секундах после отсечения крайних значений,
  как и в `run()`.
- `samplesSeconds` содержит длительности всех завершённых измеренных вызовов
  в порядке выполнения. Прогревы в эту выборку не входят.
- `statistics` содержит `count`, `meanMs`, `medianMs`, `p95Ms` и
  `compilationsPerSecond`. Эти показатели рассчитываются по всей серии до
  отсечения. При чётном числе замеров медиана равна среднему двух центральных
  значений. p95 — значение на позиции `ceil(0.95 * count)` в отсортированной
  выборке при нумерации с 1. Число компиляций в секунду равно обратной величине
  среднего времени в секундах. Для нулевого среднего оно равно `null`.

Для серий с ошибками и недоступными результатами сохраняются завершённые
замеры, а `statistics` равно `null`. В подробной таблице время отображается
в миллисекундах с тремя знаками после запятой. Метод
`Bugo\BenchmarkUtils\TimingStatistics::calculate()` рассчитывает ту же
статистику для отдельной выборки длительностей в секундах.

#### Измерение памяти PHP

`memory` показывает, на сколько МиБ пиковое потребление памяти PHP за серию
превысило объём памяти, занятый после прогрева. В режиме Warm в этот исходный
объём входит прогретый экземпляр компилятора. В режиме Cold создание и
освобождение экземпляра учитываются в каждом замере.

Перед каждым замером `BenchmarkRunner` освобождает CSS и карту предыдущего
вызова. Последний результат сохраняется после измерения памяти. Метрика
охватывает память, выделенную через аллокатор PHP. В неё не входят выделения
в нативном коде вне этого аллокатора и память дочерних процессов, таких как
Dart Sass. Используйте этот показатель вместе со временем компиляции.

#### Условия запуска в отчёте

Метод `runReport()` возвращает замеры вместе с условиями запуска. Если известны
версия компилятора и стиль выходного CSS, передайте их по имени, под которым
компилятор зарегистрирован.

```php
$report = $runner->runReport([
    'scssphp/scssphp' => [
        'version' => '2.1.0', // Укажите версию компилятора для этого прогона.
        'outputStyle' => 'compressed',
    ],
]);

$markdown = ReportGenerator::formatReport($report);
file_put_contents(__DIR__ . '/benchmark-run.md', $markdown);
```

В отчёт входят ОС, версия PHP и состояние JIT, режим Cold или Warm, настройка
карт исходников и количество серий, прогревов, замеров, операций и отсечённых
значений. Для входного SCSS указываются размер в байтах и SHA-256. Если заданы
и файл, и строка, в отчёт включаются оба входа: выбор между ними делает адаптер.
Хеш входного файла вычисляется после замеров и охватывает только этот файл.
Используйте один и тот же вход в течение всей серии.

Недоступное содержимое файла и отсутствующие сведения о компиляторе
отображаются как `N/A`. Каждый вызов `runReport()` выполняет одну серию на
компилятор и возвращает подробные результаты в `results`. Для вывода только
таблицы результатов используйте `formatTable()`.

При генерации SCSS используются следующие конструкции.

- Однострочные (`//`) и многострочные (`/* */`) комментарии
- Важные комментарии (`/*!`)
- Комментарии с интерполяцией
- Переменные с функциями CSS (`abs()`, `round()`, `ceil()`, `floor()`)
- Пользовательские функции (`@function`)
- Миксины (`@mixin`, `@include`)
- Условия (`@if`, `@else`)
- Циклы (`@for`, `@while`)
- Функции изменения цвета (`lighten()`, `darken()`, `saturate()`, `desaturate()`, `mix()`)
- Цветовые пространства CSS Color 4 (`rgb`, `hsl`, `hwb`, `lab`, `lch`, `oklab`,
  `oklch`, `color(srgb ...)`, `color(display-p3 ...)`, `color(rec2020 ...)`,
  `color(xyz ...)`)
- Функции сравнения CSS (`min()`, `max()`, `clamp()`)
- Вложенные селекторы с родительским селектором `&`
