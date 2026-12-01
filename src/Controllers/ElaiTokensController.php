<?php

namespace HubApp\Controllers;

use HubApp\Helpers\EnvHelper;
use HubApp\Helpers\RequestHelper;
use HubApp\Helpers\ResponseHelper;
use HubApp\Services\ElaiTokensService;
use InvalidArgumentException;

/**
 * Tokens do EL AI (contrato em docs/elai-tokens.md).
 *
 * Duas chaves, nas Variables do nó:
 * - ELAI_APP_TOKEN: o EL AI do Administrador (consulta a cota, registra uso,
 *   "Meu consumo"). Vai embutida no executável.
 * - ELAI_ADMIN_TOKEN: o HelpDesk interno. Só ela altera limite e chave
 *   "IA ativa" e lê o histórico de qualquer empresa. Também vale nas rotas
 *   do app.
 * As duas no header `Authorization: Bearer <token>`.
 */
class ElaiTokensController
{
    /* ---------------- EL AI (Administrador) ---------------- */

    public function cota(string $cnpj): void
    {
        $this->executar(false, $cnpj, function (string $cnpj) {
            // ?nome= (opcional): nome do local, gravado quando a empresa é registrada.
            return ElaiTokensService::cota($cnpj, (string) self::q('nome'));
        });
    }

    public function uso(string $cnpj): void
    {
        $this->executar(false, $cnpj, function (string $cnpj) {
            $corpo = RequestHelper::getJsonInputOrNull();
            if ($corpo === null) {
                throw new InvalidArgumentException('Corpo JSON inválido');
            }
            return ElaiTokensService::registrarUso($cnpj, $corpo);
        });
    }

    public function consumo(string $cnpj): void
    {
        $this->executar(false, $cnpj, function (string $cnpj) {
            $func = self::inteiro(self::q('funcionario'));
            if ($func === null) {
                throw new InvalidArgumentException('Informe ?funcionario=N');
            }
            return ElaiTokensService::consumoUsuario($cnpj, $func);
        });
    }

    /* ---------------- HelpDesk ---------------- */

    public function adminEmpresas(): void
    {
        $this->executar(true, null, function () {
            return ElaiTokensService::listarEmpresas(self::q('mes'));
        });
    }

    public function adminDetalhe(string $cnpj): void
    {
        $this->executar(true, $cnpj, function (string $cnpj) {
            $det = ElaiTokensService::detalheEmpresa($cnpj, self::q('mes'));
            if ($det === null) {
                return ['__status' => 404, 'erro' => 'Empresa sem registro no EL AI'];
            }
            return $det;
        });
    }

    public function adminHistorico(string $cnpj): void
    {
        $this->executar(true, $cnpj, function (string $cnpj) {
            return ElaiTokensService::historico(
                $cnpj,
                self::q('mes'),
                self::inteiro(self::q('funcionario')),
                self::q('tipo'),
                self::q('busca'),
                self::inteiro(self::q('pagina')) ?? 1
            );
        });
    }

    public function adminMeses(string $cnpj): void
    {
        $this->executar(true, $cnpj, function (string $cnpj) {
            return ElaiTokensService::meses($cnpj);
        });
    }

    public function adminSalvar(string $cnpj): void
    {
        $this->executar(true, $cnpj, function (string $cnpj) {
            $corpo = RequestHelper::getJsonInputOrNull();
            if ($corpo === null) {
                throw new InvalidArgumentException('Corpo JSON inválido');
            }
            return ElaiTokensService::salvarEmpresa($cnpj, $corpo);
        });
    }

    /* ---------------- Infra ---------------- */

    /** Parâmetro de query como string (?x[]=... vira null, não TypeError). */
    private static function q(string $nome): ?string
    {
        $v = $_GET[$nome] ?? null;
        return is_string($v) ? $v : null;
    }

    /** Inteiro de 0 a 2147483647 (coluna integer); fora disso ou vazio, null. */
    private static function inteiro(?string $v): ?int
    {
        if ($v === null || !preg_match('/^\d{1,10}$/', trim($v))) {
            return null;
        }
        $n = (int) trim($v);
        return $n <= 2147483647 ? $n : null;
    }

    /**
     * Autentica, valida o CNPJ e roda a ação. Resposta {"SUCCESS":true,...}
     * ou {"SUCCESS":false,"erro":...}.
     */
    private function executar(bool $admin, ?string $cnpj, callable $acao): void
    {
        if (!self::autorizado($admin)) {
            self::falha('Não autorizado', 401);
            return;
        }
        if ($cnpj !== null) {
            $cnpj = strtoupper($cnpj);
            // CNPJ (14, alfanumérico) ou CPF (11, produtor rural cadastrado como local).
            if (!preg_match('/^([0-9]{11}|[0-9A-Z]{14})$/', $cnpj)) {
                self::falha('CNPJ/CPF inválido (CNPJ com 14 dígitos ou letras, CPF com 11 dígitos, sem pontuação)', 400);
                return;
            }
        }

        try {
            $dados = $cnpj === null ? $acao() : $acao($cnpj);
        } catch (InvalidArgumentException $e) {
            self::falha($e->getMessage(), 400);
            return;
        } catch (\PDOException $e) {
            // Detalhe do banco só no log: a rota é pública.
            error_log('[elai-tokens] ' . $e->getMessage());
            // SQLSTATE 22xxx = dado recusado pelo banco (valor fora da faixa, byte
            // inválido...): é do item, não do hub. 400 tira o item da fila do
            // cliente; 503 pararia a fila inteira para sempre por um uso ruim.
            if (strncmp((string) $e->getCode(), '22', 2) === 0) {
                self::falha('Dado recusado pelo banco do EL AI', 400);
                return;
            }
            self::falha('Banco do EL AI indisponível no momento', 503);
            return;
        } catch (\Throwable $e) {
            error_log('[elai-tokens] ' . $e->getMessage());
            self::falha('Erro interno no controle de tokens', 500);
            return;
        }

        if (isset($dados['__status'])) {
            self::falha($dados['erro'] ?? 'Erro', (int) $dados['__status']);
            return;
        }
        ResponseHelper::json(['SUCCESS' => true] + $dados);
    }

    private static function autorizado(bool $admin): bool
    {
        $header = (string) RequestHelper::getHeader('Authorization');
        $apresentado = strncmp($header, 'Bearer ', 7) === 0 ? substr($header, 7) : '';
        if ($apresentado === '') {
            return false;
        }

        $tokenAdmin = (string) EnvHelper::get('ELAI_ADMIN_TOKEN', '');
        if ($tokenAdmin !== '' && hash_equals($tokenAdmin, $apresentado)) {
            return true;
        }
        if ($admin) {
            return false;
        }
        $tokenApp = (string) EnvHelper::get('ELAI_APP_TOKEN', '');
        return $tokenApp !== '' && hash_equals($tokenApp, $apresentado);
    }

    private static function falha(string $mensagem, int $status): void
    {
        ResponseHelper::json(['SUCCESS' => false, 'erro' => $mensagem], $status);
    }
}
