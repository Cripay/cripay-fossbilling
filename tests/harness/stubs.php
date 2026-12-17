<?php

/**
 * The smallest stand-ins for the FOSSBilling 0.8 classes and services Payment_Adapter_Cripay calls, backed by the
 * harness's SQLite file with FOSSBilling's table and column names, so the adapter's own SQL runs as written. They
 * follow FOSSBilling where it matters for money: ipn.php stores each delivery as a `received` transaction and answers
 * an exception with its HTTP-range code (src/ipn.php, Http/ApiResponseFactory.php), claimForProcessing() is the same
 * conditional UPDATE (modules/Invoice/ServiceTransaction.php), addFunds() adds a client_balance row and
 * payInvoiceWithCredits() pays an approved unpaid invoice from the client's balance. Test code, never shipped.
 */

namespace FOSSBilling {
    interface InjectionAwareInterface
    {
        public function setDi(\Pimple\Container $di): void;

        public function getDi(): ?\Pimple\Container;
    }

    class Exception extends \Exception
    {
        public function __construct(string $message, ?array $variables = null, int $code = 0, bool $protected = false)
        {
            parent::__construct($variables ? strtr($message, $variables) : $message, $code);
        }
    }

    class Version
    {
        public const VERSION = '0.8.9-harness';
    }
}

namespace Pimple {
    class Container implements \ArrayAccess
    {
        private array $values = [];

        public function offsetExists($key): bool
        {
            return isset($this->values[$key]);
        }

        public function offsetGet($key): mixed
        {
            return $this->values[$key];
        }

        public function offsetSet($key, $value): void
        {
            $this->values[$key] = $value;
        }

        public function offsetUnset($key): void
        {
            unset($this->values[$key]);
        }
    }
}

namespace {
    use CripayHarness\Store;

    class Payment_Exception extends FOSSBilling\Exception
    {
        public function __construct(string $message, ?array $variables = null, int $code = 0)
        {
            parent::__construct($message, $variables, $code, true);
        }
    }

    class Payment_Transaction
    {
        public const TXTYPE_PAYMENT = 'payment';
    }

    /** A row of a FOSSBilling table, like a RedBean bean. */
    #[\AllowDynamicProperties]
    abstract class HarnessModel
    {
        public const TABLE = '';

        public function __construct(array $row = [])
        {
            foreach ($row as $key => $value) {
                $this->{$key} = $value;
            }
        }
    }

    class Model_Invoice extends HarnessModel
    {
        public const TABLE = 'invoice';
        public const STATUS_UNPAID = 'unpaid';
        public const STATUS_PAID = 'paid';
        public const STATUS_CANCELED = 'canceled';
    }

    class Model_Transaction extends HarnessModel
    {
        public const TABLE = 'transaction';
        public const STATUS_RECEIVED = 'received';
        public const STATUS_PROCESSING = 'processing';
        public const STATUS_PROCESSED = 'processed';
        public const STATUS_ERROR = 'error';
    }

    class Model_Client extends HarnessModel
    {
        public const TABLE = 'client';
    }

    class Model_PayGateway extends HarnessModel
    {
        public const TABLE = 'pay_gateway';
    }

    /** $di['db']: the RedBean-style calls the adapter makes. */
    class HarnessDb
    {
        private static function model(string $type): string
        {
            return 'Model_' . $type;
        }

        public function load(string $type, $id)
        {
            $class = self::model($type);
            $row = Store::row('SELECT * FROM "' . $class::TABLE . '" WHERE id = ?', [(int) $id]);

            return $row ? new $class($row) : null;
        }

        public function getExistingModelById(string $type, $id, string $message = 'not found')
        {
            $model = $this->load($type, $id);
            if (!$model) {
                throw new \FOSSBilling\Exception($message, null, 404);
            }

            return $model;
        }

        public function findOne(string $type, string $where, array $params = [])
        {
            $class = self::model($type);
            $row = Store::row('SELECT * FROM "' . $class::TABLE . '" WHERE ' . $where . (stripos($where, 'ORDER BY') === false ? '' : '') . ' LIMIT 1', $params);

            return $row ? new $class($row) : null;
        }

        public function store(HarnessModel $model): int
        {
            $values = get_object_vars($model);
            $id = isset($values['id']) ? (int) $values['id'] : 0;
            unset($values['id']);
            if ($id) {
                Store::update($model::TABLE, $id, $values);

                return $id;
            }

            return $model->id = Store::insert($model::TABLE, $values);
        }

        public function exec(string $sql, array $params = []): int
        {
            $statement = Store::pdo()->prepare($sql);
            $statement->execute($params);

            return $statement->rowCount();
        }
    }

    /** $di['dbal']: MySQL's named locks as file locks, everything else run on SQLite. */
    class HarnessDbal
    {
        public function fetchOne(string $sql, array $params = [])
        {
            if (stripos($sql, 'GET_LOCK') !== false) {
                return Store::lock((string) reset($params)) ? 1 : 0;
            }
            if (stripos($sql, 'RELEASE_LOCK') !== false) {
                Store::unlock((string) reset($params));

                return 1;
            }
            $row = Store::row($sql, $params);

            return $row ? reset($row) : false;
        }
    }

    class HarnessLogger
    {
        public function setChannel(string $channel): self
        {
            return $this;
        }

        public function __call(string $level, array $args): void
        {
            $format = (string) array_shift($args);
            Store::log($level, $args ? vsprintf($format, $args) : $format);
        }
    }

    /** The Invoice, Invoice Transaction and Client services, the parts the adapter uses. */
    class HarnessServices
    {
        public function getTotalWithTax(Model_Invoice $invoice): float
        {
            return (float) $invoice->total;
        }

        public function isInvoiceTypeDeposit(Model_Invoice $invoice): bool
        {
            return false;
        }

        public function approveInvoice(Model_Invoice $invoice, array $data): bool
        {
            Store::rows('UPDATE invoice SET approved = 1 WHERE id = ?', [$invoice->id]);

            return true;
        }

        public function markAsPaid(Model_Invoice $invoice): bool
        {
            Store::rows('UPDATE invoice SET status = ?, paid_at = ? WHERE id = ?', [Model_Invoice::STATUS_PAID, date('Y-m-d H:i:s'), $invoice->id]);

            return true;
        }

        public function payInvoiceWithCredits(Model_Invoice $invoice): bool
        {
            $fresh = Store::row('SELECT * FROM invoice WHERE id = ?', [$invoice->id]);
            $balance = Store::row('SELECT COALESCE(SUM(amount), 0) AS b FROM client_balance WHERE client_id = ?', [$fresh['client_id']]);
            if ($fresh['status'] === Model_Invoice::STATUS_UNPAID && (int) $fresh['approved'] === 1 && (float) $balance['b'] + 0.000001 >= (float) $fresh['total']) {
                Store::insert('client_balance', ['client_id' => $fresh['client_id'], 'type' => 'invoice', 'rel_id' => (string) $invoice->id, 'description' => 'Invoice payment', 'amount' => '-' . $fresh['total'], 'created_at' => date('Y-m-d H:i:s')]);
                $this->markAsPaid($invoice);
            }

            return true;
        }

        public function claimForProcessing(int $id): bool
        {
            return (new HarnessDb())->exec("UPDATE \"transaction\" SET status = 'processing', updated_at = ? WHERE id = ? AND status IN ('received', 'error')", [date('Y-m-d H:i:s'), $id]) > 0;
        }

        public function addFunds(Model_Client $client, $amount, $description, array $data = []): bool
        {
            Store::insert('client_balance', ['client_id' => $client->id, 'type' => $data['type'] ?? 'gift', 'rel_id' => isset($data['rel_id']) ? (string) $data['rel_id'] : null, 'description' => $description, 'amount' => (string) $amount, 'created_at' => date('Y-m-d H:i:s')]);
            if (Store::setting('fail_after_add_funds')) {
                Store::setSetting('fail_after_add_funds', false);

                throw new \FOSSBilling\InformationException('Simulated failure after the client was credited');
            }

            return true;
        }
    }

    /** Opens the harness database with FOSSBilling's table and column names. */
    function harness_boot(): void
    {
        Store::pdo(Store::SCHEMA . <<<'SQL'
CREATE TABLE client (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT, currency TEXT);
CREATE TABLE invoice (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, currency TEXT, total TEXT, status TEXT, approved INTEGER, serie TEXT, nr TEXT, hash TEXT, paid_at TEXT);
CREATE TABLE "transaction" (id INTEGER PRIMARY KEY AUTOINCREMENT, gateway_id INTEGER, invoice_id INTEGER, txn_id TEXT, txn_status TEXT, amount TEXT, currency TEXT, type TEXT, status TEXT, ip TEXT, ipn TEXT, note TEXT, error TEXT, error_code TEXT, created_at TEXT, updated_at TEXT);
CREATE TABLE client_balance (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, type TEXT, rel_id TEXT, description TEXT, amount TEXT, created_at TEXT);
SQL);
    }

    function harness_di(): Pimple\Container
    {
        $di = new Pimple\Container();
        $services = new HarnessServices();
        $di['db'] = new HarnessDb();
        $di['dbal'] = new HarnessDbal();
        $di['logger'] = new HarnessLogger();
        $di['mod_service'] = static fn (string $name, string $sub = '') => $services;

        return $di;
    }
}

namespace FOSSBilling {
    class InformationException extends Exception
    {
    }
}
