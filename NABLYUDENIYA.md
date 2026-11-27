# Наблюдения о совместимости

Я вызывал Office SDK v1 вместе с документами Vaulter так, как это сделал бы хост. Повтор каждого начавшегося вызова дал тот же основной результат. Обещание протокола, код ошибки и миграции я не менял: поломки обратной совместимости эти прогоны не показали.

## Предложение правки документа

Хост создал документ `Contract` с абзацем `Pay in 15 days and ship in 5 days.` и блоком `p1`. Дальше я вызвал `Office::handle`: `office.read` блока, `office.prepare` команды `text.replace_exact@1` (`15 days` → `30 days`), затем `ResolveProposal` от другого участника с правом владельца и `office.commit`.

Оба раза: чтение, подготовка и подтверждение успешны, commit успешен, код ошибки пустой, текст стал `Pay in 30 days and ship in 5 days.`, версия состояния 2. Обратную совместимость это не ломает.

## HTTP без контекста вызова

Я отправил на `POST /api/vaulter-ai/v1/operations` конверт v1 `office.search` с `input.query` = `alpha` и не подменял `CallContextResolver`. Оба раза ответ 401 и код `authentication_required`, `retryable` = false, `next_action` = `stop`. Так и задумано: без резолвера хоста доступ закрыт. Обратную совместимость это не ломает.

Первая черновая форма с полем `operation: read` получила 400 `invalid_request`. Это не поломка: операция называется `office.read` / `office.search`. После правильного имени конверта пришёл 401, как в контракте провода.

## Клиент Python

Я вызвал `OfficeClient` с адресом `file:///tmp/office`. Оба раза `ValueError`: `Office endpoint must be an absolute http(s) URL, got 'file:///tmp/office'`. Это обещание README, оно держится.

## Чтение книги Vaulter Sheets

Через `Office::handle` и `SheetCommandFixture` я прочитал каталог только что созданной книги: `office.read`, селектор `sheet_catalog`. Оба раза чтение успешно, вид `sheet_catalog`, лист `expenses`, кода ошибки нет. Связка с Vaulter Sheets на этом чтении жива. Обратную совместимость это не ломает.

## Node и composer test

Проверка `engines.node` `>=26.13.1` дважды закончилась `Node >= 26.13.1 required, got 24.12.0`, код 1. `@vaulter/ai-vue` я не считаю пройденным.

`scripts/dev/prepare-siblings.sh`, который запускает `composer test`, оба раза остановился одной и той же ошибкой: `Node.js 24.12.0 found; >=26.13.1 is required`, код 1. Собранный `dist` пакета `@vaulter/vue` старше исходников, поэтому скрипт не может честно пропустить сборку. Это среда, а не сломанный контракт Office.
