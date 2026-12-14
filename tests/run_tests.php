<?php

declare(strict_types=1);
/**
 * Offline test harness for the PayFast adapter.
 * Uses small stand-ins for the FOSSBilling classes, so no FOSSBilling install is needed.
 * Run: php tests/run_tests.php
 */

namespace FOSSBilling {
    interface InjectionAwareInterface
    {
        public function setDi(\Pimple\Container $di): void;

        public function getDi(): ?\Pimple\Container;
    }
}

namespace Pimple {
    class Container implements \ArrayAccess
    {
        public array $v = [];

        public function offsetExists(mixed $o): bool
        {
            return isset($this->v[$o]);
        }

        public function offsetGet(mixed $o): mixed
        {
            $x = $this->v[$o];

            return $x instanceof \Closure ? $x() : $x;
        }

        public function offsetSet(mixed $o, mixed $val): void
        {
            $this->v[$o] = $val;
        }

        public function offsetUnset(mixed $o): void
        {
            unset($this->v[$o]);
        }
    }
}

namespace {
    class Payment_Exception extends Exception
    {
        public function __construct(string $message, ?array $vars = null, int $code = 0)
        {
            parent::__construct($message, $code);
        }
    }

    class Payment_Transaction
    {
        public const TXTYPE_PAYMENT = 'payment';
    }

    class Model_Transaction
    {
        public const STATUS_RECEIVED = 'received';
        public const STATUS_PROCESSING = 'processing';
        public const STATUS_PROCESSED = 'processed';
        public const STATUS_ERROR = 'error';
        public ?int $id = null;
        public ?int $invoice_id = null;
        public ?int $gateway_id = 1;
        public ?string $status = 'received';
        public ?string $txn_id = null;
        public ?string $txn_status = null;
        public ?string $type = null;
        public $amount = null;
        public ?string $currency = null;
        public ?string $note = null;
        public ?string $error = null;
        public $error_code = null;
        public ?string $updated_at = null;
    }

    class Model_Invoice
    {
        public const STATUS_PAID = 'paid';
        public const STATUS_UNPAID = 'unpaid';
        public int $id = 7;
        public int $client_id = 3;
        public string $status = 'unpaid';
        public string $currency = 'PKR';
        public bool $approved = true;
        public string $serie = 'INV';
        public int $nr = 7;
    }

    class Model_Client
    {
        public int $id = 3;
    }

    function __trans(string $s): string
    {
        return $s;
    }

    class FakeLogger
    {
        public array $lines = [];

        public function __call(string $n, array $a): void
        {
            $this->lines[] = $n . ': ' . vsprintf($a[0], array_slice($a, 1));
        }
    }

    class FakeDb
    {
        public array $stored = [];
        public array $trashed = [];
        public array $models = [];
        public ?Model_Transaction $duplicate = null;

        public function getExistingModelById(string $t, int $id, string $m = ''): object
        {
            return $this->models[$t];
        }

        public function store($m): void
        {
            $this->stored[] = $m;
        }

        public function trash($m): void
        {
            $this->trashed[] = $m;
        }

        public function findOne(string $t, string $sql, array $p = []): ?object
        {
            return $this->duplicate;
        }
    }

    class FakeDbal
    {
        public array $balanceCredits = 0 ? [] : [];
        public int $lockResult = 1;
        public int $count = 0;
        public array $queries = [];

        public function fetchOne(string $sql, array $p = []): mixed
        {
            $this->queries[] = $sql;
            if (str_contains($sql, 'GET_LOCK')) {
                return $this->lockResult;
            }
            if (str_contains($sql, 'RELEASE_LOCK')) {
                return 1;
            }

            return $this->count;
        }
    }

    class FakeInvoiceService
    {
        public float $total = 1000.00;
        public array $calls = [];
        public bool $deposit = false;

        public function getTotalWithTax($i): float
        {
            return $this->total;
        }

        public function validatePaymentAmount(float $r, float $e): void
        {
            if ($r < $e - 0.01) {
                throw new Payment_Exception('Payment amount is less than invoice total');
            }
        }

        public function isInvoiceTypeDeposit($i): bool
        {
            return $this->deposit;
        }

        public function approveInvoice($i, $d): void
        {
            $this->calls[] = 'approve';
        }

        public function payInvoiceWithCredits($i): void
        {
            $this->calls[] = 'payWithCredits';
            $i->status = 'paid';
        }

        public function markAsPaid($i): void
        {
            $this->calls[] = 'markAsPaid';
            $i->status = 'paid';
        }

        public function toApiArray($i, $deep = false): array
        {
            return ['currency' => 'PKR', 'serie' => 'INV', 'nr' => 7, 'buyer' => ['email' => 'a@b.pk', 'phone' => '3001234567', 'phone_cc' => '92']];
        }
    }

    class FakeTxService
    {
        public bool $claim = true;

        public function claimForProcessing(int $id): bool
        {
            return $this->claim;
        }
    }

    class FakeClientService
    {
        public array $funds = [];

        public function addFunds($c, $amount, $desc, $extra): void
        {
            $this->funds[] = [$amount, $desc, $extra];
        }
    }

    class FakeResponse
    {
        public function __construct(private int $status, private string $body)
        {
        }

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function getContent(bool $t = true): string
        {
            return $this->body;
        }
    }

    class FakeHttp
    {
        public array $requests = [];
        public int $status = 200;
        public string $body = '{"MERCHANT_ID":"102","ACCESS_TOKEN":"tok-123","NAME":"x"}';
        public bool $throw = false;

        public function withOptions(array $o): self
        {
            return $this;
        }

        public function request(string $m, string $url, array $o): FakeResponse
        {
            if ($this->throw) {
                throw new RuntimeException('connect failed secret-key-xyz');
            }
            $this->requests[] = [$m, $url, $o];

            return new FakeResponse($this->status, $this->body);
        }
    }

    require __DIR__ . '/../library/Payment/Adapter/PayFast.php';

    // ---------- tiny test framework ----------
    $pass = 0;
    $fail = 0;
    function check(string $name, bool $cond): void
    {
        global $pass, $fail;
        if ($cond) {
            ++$pass;
            echo "  ok   $name\n";
        } else {
            ++$fail;
            echo "  FAIL $name\n";
        }
    }
    function throwsCode(callable $fn, int $code): bool
    {
        try {
            $fn();
        } catch (Payment_Exception $e) {
            return $e->getCode() === $code;
        }

        return false;
    }

    const MID = '102';
    const KEY = 'secret-key-xyz';

    function build(array $cfg = []): array
    {
        $di = new Pimple\Container();
        $di['db'] = $db = new FakeDb();
        $di['dbal'] = $dbal = new FakeDbal();
        $di['logger'] = $log = new FakeLogger();
        $di['http_client'] = $http = new FakeHttp();
        $inv = new FakeInvoiceService();
        $txs = new FakeTxService();
        $cs = new FakeClientService();
        $di['mod_service'] = fn () => function (string $n, ?string $sub = null) use ($inv, $txs, $cs) {
            return match (true) {
                $sub === 'Transaction' => $txs,
                strtolower($n) === 'client' => $cs,
                default => $inv,
            };
        };
        $tx = new Model_Transaction();
        $tx->id = 55;
        $tx->invoice_id = 7;
        $db->models = ['Transaction' => $tx, 'Invoice' => new Model_Invoice(), 'Client' => new Model_Client()];

        $a = new Payment_Adapter_PayFast($cfg + [
            'test_mode' => true, 'merchant_name' => 'UniqSMTP',
            'test_merchant_id' => MID, 'test_secured_key' => KEY,
            'redirect_url' => 'https://b.example/ipn.php?gateway_id=1&invoice_id=7&redirect=1',
            'notify_url' => 'https://b.example/ipn.php?gateway_id=1&invoice_id=7',
            'auto_redirect' => true,
        ]);
        $a->setDi($di);

        return compact('a', 'di', 'db', 'dbal', 'log', 'http', 'inv', 'txs', 'cs', 'tx');
    }

    function cb(string $basket, string $code = '000', array $extra = []): array
    {
        $post = array_merge([
            'basket_id' => $basket, 'err_code' => $code, 'transaction_id' => 'TX-1',
            'validation_hash' => Payment_Adapter_PayFast::calculateValidationHash($basket, KEY, MID, $code),
            'amount' => '1000.00', 'transaction_currency' => 'PKR', 'err_msg' => 'Processed',
        ], $extra);

        return ['get' => [], 'post' => $post];
    }

    echo "Hash & helpers\n";
    check('guide example hash', Payment_Adapter_PayFast::calculateValidationHash('BAS-01', 'jdnkaabcks', '102', '000') === 'e8192a7554dd699975adf39619c703a492392edf5e416a61e183866ecdf6a2a2');
    check('basket round trip', Payment_Adapter_PayFast::parseBasketId('FB123-abcdef') === 123);
    check('basket rejects foreign', Payment_Adapter_PayFast::parseBasketId('BAS-01') === null);
    check('basket rejects bad suffix', Payment_Adapter_PayFast::parseBasketId('FB12-ZZZZZZ') === null);
    check('basket rejects zero id', Payment_Adapter_PayFast::parseBasketId('FB0-abcdef') === null);
    check('buildBasketId format', preg_match('/^FB7-[0-9a-f]{6}$/', Payment_Adapter_PayFast::buildBasketId(7)) === 1);
    check('amount 2 decimals', Payment_Adapter_PayFast::formatAmount(1000) === '1000.00');
    check('amount rounding', Payment_Adapter_PayFast::formatAmount(1234.567) === '1234.57');
    check('amount no thousands sep', Payment_Adapter_PayFast::formatAmount(1234567.5) === '1234567.50');

    echo "Config\n";
    $c = Payment_Adapter_PayFast::getConfig();
    check('config shape', $c['supports_one_time_payments'] === true && $c['supports_subscriptions'] === false && isset($c['form']['secured_key']));
    check('secret flags', ($c['form']['secured_key'][1]['secret'] ?? false) && ($c['form']['test_secured_key'][1]['secret'] ?? false));
    check('missing creds throws 4001', throwsCode(fn () => new Payment_Adapter_PayFast(['test_mode' => true, 'merchant_name' => 'x']), 4001));
    check('live mode needs live creds', throwsCode(fn () => new Payment_Adapter_PayFast(['test_mode' => false, 'merchant_name' => 'x', 'test_merchant_id' => '1', 'test_secured_key' => 'k']), 4001));

    echo "getHtml\n";
    $t = build();
    $html = $t['a']->getHtml(null, 7, false);
    $req = $t['http']->requests[0];
    parse_str($req[2]['body'], $tokBody);
    check('token via POST to UAT', $req[0] === 'POST' && $req[1] === 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken');
    check('token body has key, not in URL', $tokBody['SECURED_KEY'] === KEY && !str_contains($req[1], KEY));
    check('token user-agent set', str_starts_with($req[2]['headers']['User-Agent'], 'FOSSBilling-PayFast/'));
    check('form posts to PostTransaction UAT', str_contains($html, 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/PostTransaction'));
    check('form never contains secret', !str_contains($html, KEY));
    preg_match_all('/name="([^"]+)" value="([^"]*)"/', $html, $m);
    $f = array_combine($m[1], array_map('html_entity_decode', $m[2]));
    foreach (['MERCHANT_ID', 'MERCHANT_NAME', 'TOKEN', 'PROCCODE', 'TXNAMT', 'CUSTOMER_MOBILE_NO', 'CUSTOMER_EMAIL_ADDRESS', 'SIGNATURE', 'VERSION', 'TXNDESC', 'SUCCESS_URL', 'FAILURE_URL', 'BASKET_ID', 'ORDER_DATE', 'CHECKOUT_URL'] as $k) {
        check("mandatory field $k", isset($f[$k]) && $f[$k] !== '');
    }
    check('basket matches token request', $f['BASKET_ID'] === $tokBody['BASKET_ID']);
    check('amount identical in token + form', $f['TXNAMT'] === $tokBody['TXNAMT'] && $f['TXNAMT'] === '1000.00');
    check('token passed through', $f['TOKEN'] === 'tok-123');
    check('mobile = cc+phone digits', $f['CUSTOMER_MOBILE_NO'] === '923001234567');
    check('callback URLs wired', $f['CHECKOUT_URL'] === 'https://b.example/ipn.php?gateway_id=1&invoice_id=7' && str_contains($f['SUCCESS_URL'], 'redirect=1'));
    check('auto-submit script', str_contains($html, 'payment_form'));
    $t['http']->status = 500;
    $err = $t['a']->getHtml(null, 7, false);
    check('token failure -> friendly alert', str_contains($err, 'alert-danger') && !str_contains($err, KEY));
    $t = build();
    $t['http']->throw = true;
    $err = $t['a']->getHtml(null, 7, false);
    check('transport error hides secret in logs', !str_contains(implode("\n", $t['log']->lines), KEY) && str_contains($err, 'alert-danger'));
    $t = build();
    $t['http']->body = '{"foo":"bar"}';
    check('token missing -> alert', str_contains($t['a']->getHtml(null, 7, false), 'alert-danger'));
    $t = build();
    check('subscription refused', throwsCode(fn () => $t['a']->getHtml(null, 7, true), 4002));
    $t = build(['test_store_id' => 'ST1']);
    check('store id sent when set', str_contains($t['a']->getHtml(null, 7, false), 'name="STORE_ID" value="ST1"'));
    $t = build(['test_mode' => false, 'merchant_id' => '555', 'secured_key' => 'LIVEKEY']);
    $t['a']->getHtml(null, 7, false);
    check('live mode uses live URL', $t['http']->requests[0][1] === 'https://ipg1.apps.net.pk/Ecommerce/api/Transaction/GetAccessToken');

    echo "processTransaction: success\n";
    $t = build();
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('client credited 1000', $t['cs']->funds[0][0] === 1000.0);
    check('invoice paid with credits', $t['inv']->calls === ['payWithCredits']);
    check('tx processed', $t['tx']->status === 'processed' && $t['tx']->txn_id === 'TX-1' && $t['tx']->txn_status === 'success');
    check('lock acquired and released', count(array_filter($t['dbal']->queries, fn ($q) => str_contains($q, 'RELEASE_LOCK'))) === 1);

    $t = build();
    $t['a']->processTransaction(null, 55, ['get' => cb('FB7-abcdef')['post'], 'post' => []], 1);
    check('browser GET return works too', $t['cs']->funds[0][0] === 1000.0);

    $t = build();
    $d = cb('FB7-abcdef');
    $raw = http_build_query($d['post']);
    $t['a']->processTransaction(null, 55, ['get' => [], 'post' => [], 'http_raw_post_data' => $raw], 1);
    check('raw body fallback works', count($t['cs']->funds) === 1);

    $t = build();
    $t['inv']->deposit = true;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('deposit invoice -> markAsPaid', $t['inv']->calls === ['markAsPaid']);

    $t = build();
    $t['db']->models['Invoice']->approved = false;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('unapproved invoice approved first', $t['inv']->calls === ['approve', 'payWithCredits']);

    $t = build();
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '00'), 1);
    check('err_code "00" is success', count($t['cs']->funds) === 1);

    $t = build();
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '1500.00']), 1);
    check('overpayment credits full amount', $t['cs']->funds[0][0] === 1500.0);

    $t = build();
    $p = cb('FB7-abcdef', '000', ['validation_hash' => strtoupper(Payment_Adapter_PayFast::calculateValidationHash('FB7-abcdef', KEY, MID, '000'))]);
    $t['a']->processTransaction(null, 55, $p, 1);
    check('uppercase hash accepted', count($t['cs']->funds) === 1);

    $t = build();
    $p = cb('FB7-abcdef');
    $p['post']['BASKET_ID'] = $p['post']['basket_id'];
    unset($p['post']['basket_id']);
    $p['post']['ERR_CODE'] = $p['post']['err_code'];
    unset($p['post']['err_code']);
    $t['a']->processTransaction(null, 55, $p, 1);
    check('parameter names case-insensitive', count($t['cs']->funds) === 1);

    echo "processTransaction: security\n";
    $t = build();
    $p = cb('FB7-abcdef');
    $p['post']['validation_hash'] = str_repeat('a', 64);
    check('bad hash -> 401', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 401) && !$t['cs']->funds);

    $t = build();
    $p = cb('FB7-abcdef');
    $p['post']['err_code'] = '000';
    $p['post']['validation_hash'] = Payment_Adapter_PayFast::calculateValidationHash('FB7-abcdef', KEY, MID, '001');
    check('hash bound to err_code', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 401));

    $t = build();
    $p = cb('FB7-abcdef');
    $p['post']['basket_id'] = 'FB8-abcdef';
    check('hash bound to basket', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 401));

    $t = build();
    $t['a']->processTransaction(null, 55, ['get' => ['gateway_id' => '3', 'invoice_id' => '7', 'redirect' => '1'], 'post' => []], 1);
    check('empty browser return: noted, no error, nothing credited', $t['tx']->status === 'processed' && !$t['cs']->funds && $t['tx']->txn_id === null && str_contains($t['tx']->note, 'Customer returned') && $t['inv']->calls === []);

    $t = build();
    $t['a']->processTransaction(null, 55, ['get' => ['gateway_id' => '3', 'invoice_id' => '7', 'redirect' => '1', 'err_code' => '901', 'err_msg' => 'Customer cancel transaction', 'basket_id' => 'FB7-a7cd7d', 'transaction_amount' => '133'], 'post' => []], 1);
    check('real cancel redirect (901, no hash): unverified note, no error, nothing credited', $t['tx']->status === 'processed' && !$t['cs']->funds && $t['tx']->txn_id === null && str_contains($t['tx']->note, 'unverified') && str_contains($t['tx']->note, 'Customer cancel transaction') && $t['inv']->calls === []);

    $t = build();
    $p = cb('FB7-abcdef');
    unset($p['post']['validation_hash']);
    check('success without hash rejected (400)', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 400) && !$t['cs']->funds);

    $t = build();
    check('missing parameters -> 400', throwsCode(fn () => $t['a']->processTransaction(null, 55, ['get' => [], 'post' => ['err_code' => '000']], 1), 400));

    $t = build();
    check('foreign basket id -> 400', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('BAS-01'), 1), 400));

    $t = build();
    $t['tx']->invoice_id = 9;
    check('basket for other invoice than URL -> 400', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1), 400) && !$t['cs']->funds);

    $t = build();
    $t['tx']->invoice_id = null;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('invoice bound from basket when URL lacks it', $t['tx']->invoice_id === 7 && count($t['cs']->funds) === 1);

    $t = build();
    check('missing transaction_id on success -> 400', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['transaction_id' => '']), 1), 400));

    echo "processTransaction: amounts\n";
    $t = build();
    check('underpayment rejected (strict)', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '500.00']), 1), 0) && !$t['cs']->funds && $t['tx']->txn_id === null);

    // PayFast converts USD invoices to PKR and reports PKR: invoice (PKR in the fake) vs reported USD, and the real case below.
    $t = build();
    $t['db']->models['Invoice']->currency = 'USD';
    $t['inv']->total = 10.0;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '2825.72', 'transaction_currency' => 'PKR']), 1);
    check('USD invoice paid via PKR conversion credits invoice currency', $t['cs']->funds[0][0] === 10.0 && $t['inv']->calls === ['payWithCredits'] && str_contains($t['tx']->note, '2825.72 PKR') && $t['tx']->currency === 'USD');

    $t = build();
    $t['db']->models['Invoice']->currency = 'USD';
    $t['inv']->total = 10.0;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '2825.72', 'merchant_amount' => '10.00', 'transaction_currency' => 'PKR']), 1);
    check('converted payment with matching merchant_amount accepted (real UAT payload)', count($t['cs']->funds) === 1);

    $t = build();
    $t['db']->models['Invoice']->currency = 'USD';
    $t['inv']->total = 10.0;
    check('converted payment with merchant_amount below invoice rejected', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '282.57', 'merchant_amount' => '1.00', 'transaction_currency' => 'PKR']), 1), 0) && !$t['cs']->funds);

    $t = build(['currency_mismatch' => 'reject']);
    $t['db']->models['Invoice']->currency = 'USD';
    $t['inv']->total = 10.0;
    check('conversion rejected when configured', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '2825.72', 'transaction_currency' => 'PKR']), 1), 0) && !$t['cs']->funds);

    $t = build();
    $t['db']->models['Invoice']->currency = 'USD';
    $t['inv']->total = 10.0;
    $p = cb('FB7-abcdef', '000', ['transaction_currency' => 'PKR']);
    unset($p['post']['amount']);
    check('conversion without any amount rejected', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 0) && !$t['cs']->funds);

    $t = build();
    $t['db']->models['Invoice']->currency = 'USD';
    $t['inv']->total = 10.0;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '10.00', 'transaction_currency' => 'USD']), 1);
    check('same currency still checked normally', $t['cs']->funds[0][0] === 10.0 && !str_contains((string) $t['tx']->note, 'converted'));

    $t = build();
    $p = cb('FB7-abcdef');
    unset($p['post']['amount'], $p['post']['transaction_currency']);
    check('missing amount rejected (strict)', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 0) && !$t['cs']->funds);

    $t = build();
    $p = cb('FB7-abcdef');
    unset($p['post']['amount']);
    $p['post']['transaction_amount'] = '1000.00';
    $t['a']->processTransaction(null, 55, $p, 1);
    check('falls back to transaction_amount', count($t['cs']->funds) === 1);

    $t = build(['amount_check' => 'relaxed']);
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '900.00']), 1);
    check('relaxed credits full total + warns', $t['cs']->funds[0][0] === 1000.0 && str_contains(implode("\n", $t['log']->lines), 'differs'));

    $t = build();
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '1,000.00']), 1);
    check('thousands separator parsed', $t['cs']->funds[0][0] === 1000.0);

    echo "processTransaction: idempotency & concurrency\n";
    $t = build();
    $t['tx']->status = 'processed';
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('already processed row ignored', !$t['cs']->funds);

    $t = build();
    $dup = new Model_Transaction();
    $dup->id = 40;
    $t['db']->duplicate = $dup;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('duplicate txn row trashed, not credited', count($t['db']->trashed) === 1 && !$t['cs']->funds);

    $t = build();
    $t['dbal']->count = 1;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('balance already credited -> no double credit', !$t['cs']->funds && $t['inv']->calls === ['payWithCredits']);

    $t = build();
    $t['txs']->claim = false;
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('claim lost -> no credit', !$t['cs']->funds);

    $t = build();
    $t['dbal']->lockResult = 0;
    check('lock timeout -> 503', throwsCode(fn () => $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1), 503) && !$t['cs']->funds);

    $t = build();
    try {
        $t['inv']->total = 1000.0;
        $t['db']->models['Invoice']->status = 'unpaid';
        $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '000', ['amount' => '1.00']), 1);
    } catch (Payment_Exception) {
    }
    check('lock released after exception', count(array_filter($t['dbal']->queries, fn ($q) => str_contains($q, 'RELEASE_LOCK'))) === 1);

    $t = build();
    $t['db']->models['Invoice']->status = 'paid';
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef'), 1);
    check('already-paid invoice: money kept as balance, no pay call', $t['cs']->funds[0][0] === 1000.0 && $t['inv']->calls === [] && str_contains((string) $t['tx']->note, 'client balance'));

    echo "processTransaction: unsuccessful payments\n";
    $t = build();
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '106', ['err_msg' => 'Card declined']), 1);
    check('failure recorded, no credit, no txn_id', !$t['cs']->funds && $t['tx']->txn_status === 'failed' && $t['tx']->txn_id === null && $t['tx']->status === 'processed' && str_contains($t['tx']->note, 'Card declined'));

    $t = build();
    $t['a']->processTransaction(null, 55, cb('FB7-abcdef', '001'), 1);
    check('pending recorded as pending', $t['tx']->txn_status === 'pending' && !$t['cs']->funds);

    $t = build();
    $p = cb('FB7-abcdef', '106');
    $p['post']['validation_hash'] = 'bad';
    check('failure callbacks are authenticated too', throwsCode(fn () => $t['a']->processTransaction(null, 55, $p, 1), 401));

    echo "getInvoiceId\n";
    $t = build();
    check('getInvoiceId from basket', $t['a']->getInvoiceId(cb('FB42-abcdef')) === 42);
    check('getInvoiceId null for junk', $t['a']->getInvoiceId(['post' => ['basket_id' => 'x']]) === null);

    echo "\n$pass passed, $fail failed\n";
    exit($fail > 0 ? 1 : 0);
}
