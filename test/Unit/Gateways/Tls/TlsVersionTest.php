<?php

namespace GlobalPayments\Api\Tests\Unit\Gateways\Tls;

use GlobalPayments\Api\Entities\Enums\Environment;
use GlobalPayments\Api\Entities\Exceptions\GatewayException;
use GlobalPayments\Api\Gateways\Gateway;
use GlobalPayments\Api\Terminals\ConnectionConfig;
use GlobalPayments\Api\Terminals\Enums\ConnectionModes;
use GlobalPayments\Api\Terminals\PAX\Interfaces\PaxTcpInterface;
use PHPUnit\Framework\TestCase;

/**
 * Connects to a local `openssl s_server` limited to one TLS version and checks which
 * version each transport negotiates.
 */
class TlsVersionTest extends TestCase
{
    private static string $workDir;
    private static string $certFile;
    private $server;
    private int $port;

    public static function setUpBeforeClass(): void
    {
        if (trim((string) shell_exec('command -v openssl')) === '') {
            self::markTestSkipped('openssl CLI is required');
        }
        self::$workDir = sys_get_temp_dir() . '/gp-tls-test-' . bin2hex(random_bytes(8));
        if (!mkdir(self::$workDir, 0700)) {
            self::markTestSkipped('Could not create a private temp directory');
        }
        self::$certFile = self::$workDir . '/cert.pem';
        exec(sprintf(
            'openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-384 -nodes -days 1 -subj /CN=localhost '
            . '-addext subjectAltName=DNS:localhost -keyout %s -out %s 2>&1',
            escapeshellarg(self::$workDir . '/key.pem'),
            escapeshellarg(self::$certFile)
        ), $output, $code);
        if ($code !== 0) {
            self::markTestSkipped('Could not create test certificate: ' . implode("\n", $output));
        }
    }

    public static function tearDownAfterClass(): void
    {
        array_map('unlink', glob(self::$workDir . '/*'));
        @rmdir(self::$workDir);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    public function testGatewayNegotiatesTls13()
    {
        if (curl_version()['version_number'] < 0x073400) {
            $this->markTestSkipped('libcurl older than 7.52 has no TLS 1.3');
        }
        $this->startServer('-tls1_3');
        $this->assertStringContainsString('Protocol  : TLSv1.3', $this->gatewayRequest());
    }

    public function testGatewayStillAcceptsTls12()
    {
        $this->startServer('-tls1_2');
        $this->assertStringContainsString('Protocol  : TLSv1.2', $this->gatewayRequest());
    }

    public function testPaxSslTcpNegotiatesTls13()
    {
        if (OPENSSL_VERSION_NUMBER < 0x10101000) {
            $this->markTestSkipped('PHP is linked against an OpenSSL without TLS 1.3');
        }
        $this->startServer('-tls1_3');
        $this->assertEquals('TLSv1.3', $this->paxTcpProtocol());
    }

    public function testPaxSslTcpStillAcceptsTls12()
    {
        $this->startServer('-tls1_2');
        $this->assertEquals('TLSv1.2', $this->paxTcpProtocol());
    }

    public function testPaxSslTcpTlsFailureThrowsGatewayException()
    {
        $this->startServer('-tls1_1 -cipher DEFAULT@SECLEVEL=0');
        $this->expectException(GatewayException::class);
        // Production code does not turn the handshake warning into an exception, so neither does this test.
        set_error_handler(fn() => true, E_WARNING);
        try {
            $this->paxTcpProtocol();
        } finally {
            restore_error_handler();
        }
    }

    private function startServer(string $versionFlag): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $command = sprintf(
            'exec openssl s_server -quiet -www -accept 127.0.0.1:%d -cert %s -key %s %s',
            $this->port,
            escapeshellarg(self::$certFile),
            escapeshellarg(self::$workDir . '/key.pem'),
            $versionFlag
        );
        $this->server = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        for ($i = 0; $i < 50; $i++) {
            $probe = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $errstr, 0.1);
            if ($probe) {
                fclose($probe);
                return;
            }
            usleep(100000);
        }
        $this->fail('openssl s_server did not start');
    }

    private function gatewayRequest(): string
    {
        $gateway = new class ('text/plain') extends Gateway {
            public function get(): string
            {
                return $this->sendRequest('GET', '/')->rawResponse;
            }
        };
        $gateway->serviceUrl = "https://localhost:{$this->port}";
        $gateway->timeout = 5;
        $gateway->environment = Environment::TEST;
        $gateway->curlOptions = [CURLOPT_CAINFO => self::$certFile, CURLOPT_NOPROXY => '*'];

        return $gateway->get();
    }

    private function paxTcpProtocol(): string
    {
        $config = new ConnectionConfig();
        $config->connectionMode = ConnectionModes::SSL_TCP;
        $config->ipAddress = '127.0.0.1';
        $config->port = (string) $this->port;
        $config->timeout = 5;

        $interface = new PaxTcpInterface($config);
        $interface->connect();
        $connection = (new \ReflectionProperty(PaxTcpInterface::class, 'tcpConnection'));
        $connection->setAccessible(true);
        $protocol = stream_get_meta_data($connection->getValue($interface))['crypto']['protocol'];
        $interface->disconnect();

        return $protocol;
    }
}
