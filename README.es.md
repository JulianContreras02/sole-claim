# Sole Claim

[![CI](https://github.com/JulianContreras02/sole-claim/actions/workflows/ci.yml/badge.svg)](https://github.com/JulianContreras02/sole-claim/actions/workflows/ci.yml) · [English](README.md)

Trabajo por lotes en PHP donde cada unidad se registra una vez y se cierra una vez, aunque un worker muera a la mitad. MySQL y PostgreSQL. Con Laravel o sin él.

> **Todavía sin publicar.** `composer require` funcionará desde la primera versión.

Tienes filas que necesitan un trabajo lento, casi siempre una llamada a otro sistema: enviar una factura, conciliar un pago, exportar un archivo. La librería guarda en una tabla qué filas están hechas y quién tiene las demás, y se las presta a tu job de pocas en pocas.

**Lo que promete.** Ninguna unidad de trabajo se registra dos veces ni recibe dos resultados, aunque el worker muera con SIGKILL, la cola entregue el job dos veces o la API externa se caiga. Lo que escribes dentro de `complete()`, en la misma conexión, se confirma con ese resultado o no se guarda.

**La letra pequeña.** Una unidad se puede volver a tomar cuando su intento falla o vence su plazo, así que el trabajo sí puede ejecutarse más de una vez: los efectos externos son al-menos-una-vez. Cada unidad lleva una clave de idempotencia estable; repetir la llamada solo es inocuo si el destino la respeta.

## Qué garantiza

Cada fila se probó en MySQL y en PostgreSQL. El *control* es la misma prueba sin esa protección: tiene que salir mal, o la prueba no demuestra nada.

| Cuando pasa esto | Sigues teniendo esto | Prueba | Control |
|---|---|---|---|
| Un worker muere con `SIGKILL` o por el timeout de la cola | Sus unidades vuelven al vencer su plazo, y cada una recibe un solo resultado | [muerto](tests/Guarantees/WorkersContract.php#L51 "testAfterASigkillTheRedeliveredJobClosesEverything"), [timeout](tests/Guarantees/WorkersContract.php#L81 "testAfterATimeoutOfTheQueueTheRedeliveredJobClosesEverything"), [seis workers, muertes al azar](tests/Guarantees/WorkersContract.php#L367 "testSixWorkersThatKeepBeingKilledCloseEverythingOnce") | [sin vencimiento](tests/Guarantees/WorkersContract.php#L59 "testControlWithoutTheExpiryOfTheLeaseTheUnitsOfADeadWorkerNeverComeBack"), [escribe fuera](tests/Guarantees/WorkersContract.php#L377 "testControlTheSameKillsDuplicateResultsWrittenOutsideTheClose") |
| Muere entre tu escritura y el commit | No se guarda ni tu escritura ni el resultado | [a medio escribir](tests/Guarantees/WorkersContract.php#L98 "testASigkillBetweenTheWriteAndTheCommitLeavesNoHalfResult") | [escribe fuera](tests/Guarantees/WorkersContract.php#L105 "testControlAWriteOutsideTheTransactionOfTheCloseIsRepeated") |
| El mismo job llega dos veces, o corren muchos a la vez | Mientras su plazo está vigente, una unidad es de una sola ejecución | [doble entrega](tests/Guarantees/WorkersContract.php#L126 "testADoubleDeliveryRepeatsNoCall"), [carrera de 8 procesos](tests/Guarantees/RaceContract.php#L24 "testEveryUnitIsRegisteredOnceAndHandedToOneRunOnly") | [sin plazo](tests/Guarantees/WorkersContract.php#L134 "testControlWithoutTheLeaseADoubleDeliveryRepeatsCalls"), [carrera sin plazo](tests/Guarantees/RaceContract.php#L39 "testWithoutTheLeaseThisSameRaceHandsUnitsTwice") |
| Un worker lento despierta cuando ya perdió sus unidades | `complete()` devuelve `false` y no se escribe nada suyo | [worker lento](tests/Guarantees/WorkersContract.php#L159 "testASlowWorkerThatLostItsUnitsWritesNothing"), [los dos a la vez](tests/Contract/UnitStoreContract.php#L227 "testACloseThatCrossesATakeoverLoses") | [sin token](tests/Guarantees/WorkersContract.php#L167 "testControlWithoutTheTokenBothWorkersWriteTheirResult") |
| El reloj de un worker va cinco horas adelantado o atrasado | No cambia nada: solo cuenta el reloj de la base de datos | [adelantado](tests/Guarantees/WorkersContract.php#L190 "testAWorkerFiveHoursAheadRepeatsNoCallOfALiveOne"), [adelantado y muerto](tests/Guarantees/WorkersContract.php#L219 "testTheUnitsOfAWorkerThatDiesFiveHoursAheadComeBackOnTime"), [atrasado](tests/Guarantees/WorkersContract.php#L246 "testNobodyTakesTheUnitsOfALiveProcessFiveHoursBehind") | [reloj de PHP](tests/Guarantees/WorkersContract.php#L198 "testControlWithTheClockOfPhpAWorkerFiveHoursAheadRepeatsCalls"), [y muerto](tests/Guarantees/WorkersContract.php#L226 "testControlWithTheClockOfPhpTheUnitsOfAWorkerThatDiesFiveHoursAheadDoNotComeBack"), [atrasado](tests/Guarantees/WorkersContract.php#L254 "testControlWithTheClockOfPhpTheUnitsOfAProcessFiveHoursBehindAreTaken") |
| Se corta la conexión con la base de datos durante tu llamada | Las unidades siguen siendo tuyas | [conexión cortada](tests/Guarantees/WorkersContract.php#L276 "testAWorkerThatLosesItsConnectionDuringACallKeepsItsUnits") | [bloqueo de la sesión](tests/Guarantees/WorkersContract.php#L285 "testControlALockOfTheSessionIsLostWithTheConnection") |
| Se corta al confirmar, y la respuesta se pierde | El resultado ni se repite ni se olvida | [respuesta perdida](tests/Guarantees/WorkersContract.php#L310 "testACommitWhoseAnswerIsLostIsNeitherRepeatedNorForgotten") | [repetir el cierre](tests/Guarantees/WorkersContract.php#L318 "testControlRepeatingTheCloseWhenTheAnswerIsLostDuplicatesTheResult") |
| Las mismas filas se ofrecen otra vez, o desde dos procesos | Se registran una vez | [otra vez](tests/Contract/RegisterContract.php#L20 "testAUnitIsRegisteredOnceForGood"), [dos procesos](tests/Contract/RegisterContract.php#L287 "testAUnitThatAnotherProcessRegistersMeanwhileIsNotCounted"), [carrera](tests/Guarantees/RaceContract.php#L24 "testEveryUnitIsRegisteredOnceAndHandedToOneRunOnly") | |
| Una unidad falla siempre, o mata a su worker cada vez | Las demás terminan: la mala acaba sola en su trozo | [mata a su worker](tests/Guarantees/WorkersContract.php#L340 "testAUnitThatKillsItsWorkerEndsUpAlone"), [siempre falla](tests/Contract/RunContract.php#L334 "testUnitsThatAlwaysFailDoNotStarveTheHealthyOnes") | [sin contar](tests/Guarantees/WorkersContract.php#L348 "testControlWithoutTheCountOfClaimsAUnitThatKillsItsWorkerBlocksTheRest") |
| Tu código oculta un error de la base de datos dentro de `complete()` | Nunca se da por guardado | [error oculto](tests/Contract/ConnectionContract.php#L239 "testWritesThatSwallowADeadlockAreNeverReportedAsSaved") | |
| El proceso moriría antes de que un trozo pueda acabar | La ejecución se niega a empezar y dice por qué | [alarma](tests/Contract/RunContract.php#L488 "testItRefusesToStartIfTheProcessWouldBeKilledHalfway") | |

Estas pruebas buscan una violación y no han encontrado ninguna. Es evidencia, no una demostración.

## Qué no garantiza

| | Qué puede pasar | Qué hacer |
|---|---|---|
| **Efectos externos** | Una llamada se repite si el worker muere, se congela más que el plazo o pierde la respuesta | Envía `$unit->idempotencyKey` a un sistema que la respete |
| **Intentos sin fin** | Una unidad que siempre falla se intenta en cada ejecución. No hay máximo | Ciérrala con un resultado tuyo, o escucha `UnitsStartedFailing` |
| **Trabajo lento** | Un trozo que tarda más que su plazo puede perder sus unidades una y otra vez | Trozos más pequeños, un plazo mayor y un límite de tiempo en cada llamada |
| **Recuperarse sola** | La librería no arranca nada. Si nadie envía otro job, nada vuelve | Una tarea programada, como en el ejemplo de abajo |
| **Orden, o una ejecución a la vez** | Dos ejecuciones pueden trabajar en la misma partición, con unidades distintas | Si necesitas una sola, pon un bloqueo alrededor |
| **Tiempos verdaderos** | Comprueba los números que declaras, no los que ocurren. Avisa después | Suma los límites de todas tus llamadas |
| **Lo que pierde la base de datos** | Una réplica promovida sin los últimos commits devuelve unidades ya cerradas | Replicación síncrona, y la clave de idempotencia |
| **Un reloj que salta en la base de datos** | Hacia delante, vencen todos los plazos a la vez. Hacia atrás, duran más | Mantén ese servidor sincronizado sin saltos |
| **Filas cambiadas a mano** | Borrar una unidad cerrada la registra otra vez si tu consulta aún la ofrece | Filtra el origen por fecha antes de borrar |
| **Varias bases de datos** | La tabla, tus escrituras y el origen de `Source::query()` comparten una conexión | Para otro origen, `Source::iterable()` |

El [modelo de fallos](docs/failure-model.md) (en inglés) tiene la lista completa y lo que nadie ha probado todavía: Redis, SQS, Horizon, Octane y PgBouncer.

## Cuándo no usarla

**No necesitas una librería para evitar duplicados.** Construimos el mismo job solo con Laravel y le aplicamos los mismos fallos: [nunca escribió un registro incorrecto](experiments/native-recipe/README.md). Lo que obtienes aquí es esa garantía ya construida, con una prueba para cada guarda, y utilizable fuera de Laravel.

| Si este es tu caso | Mejor |
|---|---|
| Una aplicación Laravel, relojes sincronizados y alguien que cuide ese código | [La receta](experiments/native-recipe/README.md#the-recipe) |
| El trabajo solo toca tu base de datos y tarda milisegundos | Una transacción con `FOR UPDATE SKIP LOCKED` |
| Lo que tiene que sobrevivir es el job, no la fila | [`kpconnell/laravel-jobwarden`](https://packagist.org/packages/kpconnell/laravel-jobwarden) |
| Un proceso con varios pasos, esperas o compensaciones | [Temporal](https://docs.temporal.io/) o [`durable-workflow/workflow`](https://packagist.org/packages/durable-workflow/workflow) |
| Recorrer una tabla una sola vez | [`kstmostofa/laravel-backfill`](https://packagist.org/packages/kstmostofa/laravel-backfill) |

También pierde en dos cosas que medimos: tras un `SIGKILL`, un bloqueo del motor se recupera antes (4,9 s frente a 7,2 s), y tras cinco segundos con la API caída la receta termina primero (10,2 s frente a 11,7 s). [Todas las alternativas, una por una](docs/alternatives.md) (en inglés).

## Laravel

Necesita PHP 8.5, Laravel 13 y MySQL 8.4+ o PostgreSQL 15+. La base de datos SQLite de una aplicación Laravel nueva no sirve, tampoco para las pruebas.

```bash
composer require sole-claim/sole-claim
php artisan vendor:publish --tag=sole-claim-migrations
```

Como ejemplo, esto da la bienvenida por correo a cada usuario nuevo. Anota la fecha en una columna de la aplicación:

```php
<?php // database/migrations/2026_01_02_000000_add_welcomed_at_to_users.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->timestamp('welcomed_at')->nullable());
    }
};
```

```bash
php artisan migrate
```

El job es uno normal. Recibe unas pocas unidades cada vez, hace la parte lenta y cierra cada una junto con sus propias escrituras:

```php
<?php // app/Jobs/WelcomeUsers.php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use SoleClaim\SoleClaim;
use SoleClaim\Workload;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class WelcomeUsers implements ShouldQueue
{
    use Queueable;

    // More than budgetSeconds + worstChunkSeconds, and less than retry_after in config/queue.php.
    public int $timeout = 80;

    public static function workload(): Workload
    {
        // Your estimate of what ten emails take at worst: set a "timeout" for the mailer in config/mail.php, it has none.
        // If the worker dies, its units come back 120 s after it claimed them.
        return new Workload('welcome', chunkSize: 10, worstChunkSeconds: 40, leaseSeconds: 120);
    }

    public function handle(SoleClaim $soleClaim): void
    {
        $soleClaim->run(self::workload(), 'all', budgetSeconds: 30, work: function (array $units): void {
            foreach ($units as $unit) {
                $user = User::find($unit->key);

                if ($user === null) {
                    (void) $unit->completeWithoutWriting('deleted'); // an exception here would come back every minute

                    continue;
                }

                try {
                    Mail::raw("Welcome, $user->name!", function (Message $message) use ($user, $unit): void {
                        $message->to($user->email)->subject('Welcome');
                        $message->getHeaders()->addTextHeader('Idempotency-Key', $unit->idempotencyKey);
                    });
                } catch (TransportExceptionInterface $e) {
                    $unit->fail($e); // it will be claimed again

                    continue;
                } catch (RfcComplianceException) {
                    (void) $unit->completeWithoutWriting('invalid address'); // trying again would not help

                    continue;
                }

                $closed = $unit->complete('sent', function () use ($user): void {
                    $user->forceFill(['welcomed_at' => now()])->save();
                });

                if (! $closed) {
                    Log::notice('Another worker has this user now: the email may arrive twice.', ['user' => $user->id]);
                }
            }
        });
    }
}
```

Cerrar una unidad devuelve `false` si ahora la tiene otro worker, y PHP te pide que mires esa respuesta: ignorarla lanza un aviso, que Laravel convierte en excepción. Cuando no cambie nada para ti, escribe `(void)`.

Una tarea programada registra lo nuevo y envía un job si hay algo que tomar. También es lo que recupera el trabajo de un worker muerto:

```php
<?php // routes/console.php

use App\Jobs\WelcomeUsers;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use SoleClaim\SoleClaim;
use SoleClaim\Source;

Schedule::call(function (SoleClaim $soleClaim): void {
    $registration = $soleClaim->register(WelcomeUsers::workload(), Source::query(
        "SELECT id AS unit_key, 'all' AS partition_key, id AS sort_key FROM users WHERE created_at > ?",
        [now()->subDays(3)->toDateTimeString()],
    ));

    if ($registration->invalid !== []) {
        Log::warning('Some users cannot be registered.', ['rows' => $registration->invalid]);
    }

    foreach ($soleClaim->claimable(WelcomeUsers::workload()) as $partition) {
        WelcomeUsers::dispatch();
    }
})->everyMinute()->name('welcome-users');
```

Después arranca el planificador y los workers. Este ejemplo tiene una sola partición, `'all'`, así que envía un job por minuto; con varias, por ejemplo una por país, más workers van más rápido:

```bash
php artisan schedule:work
php artisan queue:work
```

### Probar tu job

Una aplicación nueva ejecuta sus pruebas en SQLite. En `phpunit.xml`, pon en `DB_CONNECTION` y `DB_DATABASE` una base de datos MySQL o PostgreSQL que sea solo para pruebas: `RefreshDatabase` la vacía. La transacción que abre alrededor de cada prueba no cuenta como tuya.

```php
<?php // tests/Feature/WelcomeUsersTest.php

namespace Tests\Feature;

use App\Jobs\WelcomeUsers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SoleClaim\SoleClaim;
use SoleClaim\Source;
use Tests\TestCase;

class WelcomeUsersTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_welcomes_a_new_user(): void
    {
        $user = User::factory()->create();
        $registration = $this->app->make(SoleClaim::class)
            ->register(WelcomeUsers::workload(), Source::iterable([$user->id => 'all']));
        $this->assertSame(1, $registration->registered);

        WelcomeUsers::dispatchSync();

        $this->assertNotNull($user->refresh()->welcomed_at);
        $this->assertDatabaseHas('work_units', ['unit_key' => (string) $user->id, 'outcome' => 'sent']);
    }
}
```

### Ajustes

Publícalos solo para cambiarlos: `php artisan vendor:publish --tag=sole-claim-config`.

| Ajuste | Por defecto | |
|---|---|---|
| `connection` | la de por defecto | Tiene que ser la conexión con la que escriben tus jobs |
| `table` | `work_units` | Ponlo antes de ejecutar la migración. 47 caracteres como mucho, contando el prefijo de la conexión |

## Sin Laravel

Crea la tabla con [`resources/schema/mysql.sql`](resources/schema/mysql.sql) o [`pgsql.sql`](resources/schema/pgsql.sql) y llama a `SoleClaim::usingPdo($pdo)`. [Este ejemplo](examples/plain-php.php) emite una factura por cada pedido pagado, desde cron.

El núcleo no instala ni carga nada de Laravel.

## Versiones

| | Probadas en cada subida |
|---|---|
| PHP | 8.5, 8.6 |
| Laravel, opcional | 13 |
| MySQL | 8.4, 9.7 |
| PostgreSQL | 15, 16, 17, 18, 19 |

Solo versiones con soporte activo, y de MySQL solo las de largo plazo. [Por qué, y qué pasa cuando una sale](docs/decisions/0006-supported-versions.md) (en inglés). MariaDB y SQLite no están soportadas.

## Más

En inglés:

- [Por qué está hecha así](docs/decisions/README.md): nueve decisiones, y qué se rechazó en cada una.
- [El modelo de fallos](docs/failure-model.md) y [las alternativas](docs/alternatives.md).
- [Cómo ejecutar las pruebas](CONTRIBUTING.md), [qué ha cambiado](CHANGELOG.md) y [cómo avisar de una vulnerabilidad](SECURITY.md).

[Licencia MIT](LICENSE).
