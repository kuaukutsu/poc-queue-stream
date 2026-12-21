## Обработка задач через внешнюю очередь Redis Stream

[![PHP Version Require](http://poser.pugx.org/kuaukutsu/poc-queue-stream/require/php)](https://packagist.org/packages/kuaukutsu/poc-queue-stream)
[![Latest Stable Version](https://poser.pugx.org/kuaukutsu/poc-queue-stream/v/stable)](https://packagist.org/packages/kuaukutsu/poc-queue-stream)
[![License](http://poser.pugx.org/kuaukutsu/poc-queue-stream/license)](https://packagist.org/packages/kuaukutsu/poc-queue-stream)
[![Psalm Level](https://shepherd.dev/github/kuaukutsu/poc-queue-stream/level.svg)](https://shepherd.dev/github/kuaukutsu/poc-queue-stream)
[![Psalm Type Coverage](https://shepherd.dev/github/kuaukutsu/poc-queue-stream/coverage.svg)](https://shepherd.dev/github/kuaukutsu/poc-queue-stream)

Очередь: **Redis** / **ValKey**

Драйвер для работы: **amphp/redis**, this package provides non-blocking access to Redis instances.

Дополнительно: support for **interceptors**,
which can be used to add functionality to the application without modifying the core code of the application.

### Installation

```shell
composer require kuaukutsu/poc-queue-stream
```

### Concept

#### push

- **XADD** — записываем только идентификаторы.
- **STRING** — полезную нагрузку записываем через `string.set` с коротким таймаутом, чтобы не было призраков.
- Идентификатор `stream.key` выбирается согласно указанной схеме (`SchemaInterface`).
- Если запись в `stream` завершилась ошибкой, то удаляем `payload` (`string.del`) и возвращаем ошибку.

Для корректной работы, прежде чем пушить задачи в очередь, необходимо:

- либо запустить подписчиков,
- либо создать группу (`XGROUP CREATE`) с подпиской на нужный стрим(ы).

#### consume

- Подписчик читает стрим через **XREADGROUP**, пробует получить сообщение из хранилища (`string.get`) и выполнить задачу.
- Если сообщения в хранилище нет, то выходим с ошибкой, стрим переносим в dead letter queue (DLQ).
- Если сообщение получено, но выполнение завершилось ошибкой, отправляем на повторный круг — точнее, оставляем в очереди (PEL); свободный консумер получит это сообщение позже через **XAUTOCLAIM** и попробует выполнить ещё раз. Таких попыток по умолчанию будет 2; после третьей попытки сообщение переносим в DLQ.
- Если для консумера задан обработчик исключений (`catch exception`), то обработка ошибок лежит на клиентском ПО, т. е. механизм DLQ работать не будет.

Сомнительно, но окей (?):

- Прочитанные сообщения «акаются» (**ACK**) пачками; также вместе с командой ACK удаляются сообщения из хранилища.
  Альтернатива: акаем по завершению таска, с одной стороны убираем await и подтверждаем здесь и сразу, 
  с другой сокращаем количество запросов.

#### чтиво

- https://redis.io/docs/latest/develop/data-types/streams/
- https://habr.com/ru/articles/456270/

### example

`tests/simulation`

#### common

```php
// необходим для внедрения зависимостей в объект задачи
$container = new Container();
$builder = (new Builder(new FactoryProxy($container)))
    ->withConfig(
        RedisConfig::fromUri('tcp://redis:6379')
    );
    
// например из аргументов получаем схему - название очереди
$schema = QueueSchemaStub::from((string)argument('schema', 'low'));
```

#### publish

```php
// где-то в своём проекте (app), через Interface и Decorator заводим сервис PublisherInterface
$publisher = $builder->buildPublisher();

// создание отложенной задачи
$task = new QueueTask(
    target: QueueHandlerStub::class,
    arguments: [
        'id' => 1,
        'name' => 'test name',
    ],
);

$publisher->push($schema, $task);
```

Или массовая публикация
```php
$batch = [];
foreach (range(1, 100) as $item) {
    $batch[] = new QueueTask(
        target: QueueHandlerStub::class,
        arguments: [
            'id' => $item,
            'name' => 'test batch',
        ],
    );
}

$publisher->pushBatch($schema, $batch);
```

#### consume

consumer.php
```php
$consumer = $builder
    // задаём обработчик ошибок, если необходимо и не устраивает глобальный TryCatchInterceptor
    ->withCatch(
        static function (?string $message, Throwable $exception): void {
            echo sprintf("data: %s\nerror: %s", $message, $exception->getMessage());
        }
    )
    ->withInterceptors(
        new ArgumentsVerifyInterceptor(),
        new ExactlyOnceInterceptor(createRedisClient('redis://redis:6379')),
        new TryCatchInterceptor(),
    )
    ->buildConsumer();
    
$consumer->consume($schema);
trapSignal([SIGTERM, SIGINT]);
$consumer->disconnect();
exit(0);
```

`Builder::withAllowedPayloadClasses(array)` возвращает новый `Builder` со списком классов,
разрешённых при десериализации. Консумер использует этот список при обычной обработке
и при повторных попытках. По умолчанию список дополнительных классов пуст (`[]`).

Принимайте сообщения только от доверенных производителей. Если аргументы задачи или атрибуты
контекста содержат DTO или перечисления, укажите имена их классов, включая классы вложенных
объектов. Эти классы должны быть доступны консумеру через автозагрузку.

```php
use App\Queue\DeliveryOptions;

$consumer = $builder
    ->withAllowedPayloadClasses([DeliveryOptions::class])
    ->buildConsumer();
```

### Метрики воркера

Подключите один подписчик через `Builder::withSubscribers()`. Он получает события чтения, обработки и записи в DLQ через существующий диспетчер. В приложении можно передать измерения в OpenTelemetry или в собственный сборщик.

```php
use kuaukutsu\poc\queue\stream\event\{
    Event,
    EventInterface,
    EventSubscriberInterface,
    MessageAttemptFinishedEvent,
    MessageAttemptStartedEvent,
    MessageDLQWrittenEvent,
    MessagesRedeliveredEvent,
    StreamOperationFailedEvent,
};

final readonly class WorkerMetrics implements EventSubscriberInterface
{
    /**
     * @param Closure(string, int|float, array<string, string>): void $record
     * @param list<string> $routingKeys
     * @param list<string> $groups
     */
    public function __construct(
        private Closure $record,
        private array $routingKeys,
        private array $groups,
    ) {
    }

    #[Override]
    public function subscriptions(): array
    {
        return [
            Event::MessageAttemptStarted->name => $this->observe(...),
            Event::MessageAttemptFinished->name => $this->observe(...),
            Event::MessagesRedelivered->name => $this->observe(...),
            Event::MessageDLQWritten->name => $this->observe(...),
            Event::StreamOperationFailed->name => $this->observe(...),
        ];
    }

    private function observe(Event $name, EventInterface $event): void
    {
        if (
            !$event instanceof MessageAttemptStartedEvent
            && !$event instanceof MessageAttemptFinishedEvent
            && !$event instanceof MessagesRedeliveredEvent
            && !$event instanceof MessageDLQWrittenEvent
            && !$event instanceof StreamOperationFailedEvent
        ) {
            return;
        }

        $base = [];
        if (in_array($event->routingKey, $this->routingKeys, true)) {
            $base['routing_key'] = $event->routingKey;
        }
        if (in_array($event->groupName, $this->groups, true)) {
            $base['group'] = $event->groupName;
        }

        $outcome = $event instanceof MessageAttemptFinishedEvent ? ['outcome' => $event->outcome->value] : [];
        $samples = match (true) {
            $event instanceof MessageAttemptStartedEvent => [
                ['queue.attempts.in_flight', 1, $base],
            ],
            $event instanceof MessageAttemptFinishedEvent => [
                ['queue.attempts.in_flight', -1, $base],
                ['queue.attempts', 1, $base + $outcome],
                ['queue.attempt.duration', $event->durationSeconds, $base + $outcome],
                ['queue.wait', $event->queueWaitSeconds, $base],
                ['queue.attempt.number', $event->attempt, $base + $outcome],
            ],
            $event instanceof MessagesRedeliveredEvent => [
                ['queue.redeliveries', $event->count, $base],
            ],
            $event instanceof MessageDLQWrittenEvent => [
                ['queue.dlq.writes', 1, $base + [
                    'outcome' => $event->outcome->value,
                    'reason' => $event->reason->value,
                ]],
            ],
            $event instanceof StreamOperationFailedEvent => [
                ['queue.operation.failures', 1, $base + [
                    'operation' => $event->operation->value,
                    'reason' => $event->reason->value,
                ]],
            ],
        };

        foreach ($samples as [$metric, $value, $attributes]) {
            if ($value !== null) {
                ($this->record)($metric, $value, $attributes);
            }
        }
    }
}

// The application prepares its instruments by metric name using the table below.
$record = static function (string $name, int|float $value, array $attributes) use ($counters, $histograms): void {
    if (isset($histograms[$name])) {
        $histograms[$name]->record($value, $attributes);
        return;
    }

    $counters[$name]->add($value, $attributes);
};

$consumer = $builder
    ->withSubscribers(new WorkerMetrics($record, ['high', 'low'], ['worker']))
    ->buildConsumer();
```

В `$counters` поместите счётчики и `UpDownCounter`, а в `$histograms` — гистограммы. Пример сохраняет `routing_key` и `group` только для значений из двух фиксированных списков. Для динамических имён можно также выбрать фиксированные категории. В атрибуты не передаются ID, payload, тексты исключений и номер попытки.

| Метрика | Инструмент | Измерение | Дополнительные атрибуты |
|---|---|---|---|
| `queue.attempts.in_flight` | UpDownCounter | +1 при старте, −1 при завершении с теми же атрибутами | |
| `queue.attempts` | Counter | +1 при завершении попытки | `outcome` |
| `queue.attempt.duration` | Histogram | Секунды от начала загрузки payload до исхода попытки | `outcome` |
| `queue.wait` | Histogram | Секунды от времени `XADD` до начала свежей попытки | |
| `queue.attempt.number` | Histogram | Номер попытки из контекста сообщения | `outcome` |
| `queue.redeliveries` | Counter | +число записей в непустой пачке `XAUTOCLAIM` | |
| `queue.dlq.writes` | Counter | +1 на попытку записи в DLQ | `outcome`, `reason` |
| `queue.operation.failures` | Counter | +1 при исключении команды или неполном `XACK` | `operation`, `reason` |

Для гистограммы длительности подойдут границы в секундах `0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10, 30, 60`. Для ожидания можно взять более длинную шкалу. Оценка ожидания использует автоматически созданный ID записи, включает планирование на воркере и зависит от часов воркера и Redis. Она пропускается при повторной доставке, неверном ID или отрицательной разнице времени. Числовой ноль записывается. Номер попытки пропускается, если payload не удалось прочитать или разобрать.

- `returned` означает штатный возврат цепочки, в том числе при пропуске дубля или перехваченном внутри цепочки исключении.
- `error` означает исключение при загрузке payload или в цепочке. `invalid_payload` означает, что данные отсутствуют или не прошли десериализацию.
- `timeout` завершает наблюдаемую попытку при `CancelledException`. Когда истекает ожидание, обработчик может продолжить работу. Подтверждение и обработка ошибки, включая запись в DLQ, лежат за пределами замера длительности и in-flight.
- Повторные доставки считаются по полученным записям, включая записи с утраченным payload. Удалённые ID из третьего элемента ответа `XAUTOCLAIM` исключаются.
- Исход `written` означает, что Redis вернул ID записи DLQ. Исход `error` означает исключение или отсутствие ID. Причина принимает одно из значений `invalid_payload`, `timeout`, `attempts_exhausted` и `handler_error`. Сохранность копии payload проверяется отдельно.
- `StreamOperationFailed` сообщает об исключениях `XREADGROUP`, `XAUTOCLAIM` и `XACK`. При `ack_mismatch` ответ `XACK` меньше числа уникальных переданных ID. Оба числа доступны в событии как `requested` и `acknowledged`. Уже подтверждённый ID может дать такое расхождение. При потере ответа фактический результат `XACK` неизвестен. [Redis XACK](https://redis.io/docs/latest/commands/xack/)

Диспетчер доставляет события отложенно через event loop и изолирует исключения подписчиков. Сетевой экспорт выполняйте вне обработчика события. При аварийном завершении процесса отложенные события могут потеряться. За остановкой воркера следит внешний мониторинг.

События измеряют попытки воркера. Для скорости публикации, баланса публикаций и обработок и полной задержки до подтверждения нужны отдельные измерения. Одна задача может дать несколько попыток. Номер из контекста может отставать от delivery count Redis после сбоя воркера или ошибки обновления payload.

#### Снимок состояния группы

Внешний опросчик может обновлять снимок, например каждые 15 секунд. Он выполняет дополнительные команды независимо от воркеров.

- `XINFO GROUPS <stream>` возвращает `lag` для ожидающих доставки записей и `pending` для доставленных записей без ACK. Выберите группу по имени и оставьте `lag` пустым, если Redis не смог его определить. [Redis XINFO GROUPS](https://redis.io/docs/latest/commands/xinfo-groups/)
- `XPENDING <stream> <group> - + 1` возвращает запись с минимальным ID, если в PEL есть записи. По первой части ID оцените возраст от `XADD`, включая ожидание до первой доставки. Для пустой выдачи оставьте возраст пустым. Точное время нахождения в PEL из этого замера неизвестно. Redis сбрасывает время простоя при повторной доставке. Для поиска максимального простоя после последней доставки потребуется обход PEL по страницам. [Redis XPENDING](https://redis.io/docs/latest/commands/xpending/)

После успешного опроса приложение целиком заменяет `$snapshot` со свежими значениями и сроком годности, например на 30 секунд по `hrtime(true)`. Используйте для `$attributes` те же ограниченные значения очереди и группы. Callback читает готовый снимок и пропускает недоступные или устаревшие значения. [OpenTelemetry PHP](https://opentelemetry.io/docs/languages/php/instrumentation/)

```php
use OpenTelemetry\API\Metrics\ObserverInterface;

$snapshot = ['expiresAt' => 0, 'values' => []];
$subscriptions = [];
foreach ([
    'queue.group.lag' => '{message}',
    'queue.group.pending' => '{message}',
    'queue.group.oldest_pending_entry_age' => 's',
] as $name => $unit) {
    $subscriptions[] = $meter->createObservableGauge($name, $unit)
        ->observe(static function (ObserverInterface $observer) use (&$snapshot, $name, $attributes): void {
            if (hrtime(true) < $snapshot['expiresAt'] && isset($snapshot['values'][$name])) {
                $observer->observe($snapshot['values'][$name], $attributes);
            }
        });
}
```

### Benchmark

```
make bench
```

```
PHPBench (1.4.3) running benchmarks...
with configuration file: /benchmark/phpbench.json
with PHP version 8.3.17, xdebug ✔, opcache ✔

\kuaukutsu\poc\queue\stream\benchmarks\PublisherRedisBench

    benchAsWhile............................I4 - Mo29.287ms (±15.55%)
    benchAsBatch............................I4 - Mo17.785ms (±2.50%)

\kuaukutsu\poc\queue\stream\benchmarks\PublisherValkeyBench

    benchAsWhile............................I4 - Mo30.377ms (±8.72%)
    benchAsBatch............................I4 - Mo17.267ms (±3.16%)

Subjects: 4, Assertions: 0, Failures: 0, Errors: 0
+----------------------+--------------+-----+------+-----+----------+----------+---------+
| benchmark            | subject      | set | revs | its | mem_peak | mode     | rstdev  |
+----------------------+--------------+-----+------+-----+----------+----------+---------+
| PublisherRedisBench  | benchAsWhile |     | 10   | 5   | 2.053mb  | 29.287ms | ±15.55% |
| PublisherRedisBench  | benchAsBatch |     | 10   | 5   | 4.589mb  | 17.785ms | ±2.50%  |
| PublisherValkeyBench | benchAsWhile |     | 10   | 5   | 2.046mb  | 30.377ms | ±8.72%  |
| PublisherValkeyBench | benchAsBatch |     | 10   | 5   | 4.589mb  | 17.267ms | ±3.16%  |
+----------------------+--------------+-----+------+-----+----------+----------+---------+
```
