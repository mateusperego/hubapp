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
            return ElaiTokensService::cota($cnpj);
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
            $func = $_GET['funcionario'] ?? '';
            if (!is_numeric($func)) {
                throw new InvalidArgumentException('Informe ?funcionario=N');
            }
            return ElaiTokensService::consumoUsuario($cnpj, (int) $func);
        });
    }

    /* ---------------- HelpDesk ---------------- */

    public function adminEmpresas(): void
    {
        $this->executar(true, null, function () {
            return ElaiTokensService::listarEmpresas($_GET['mes'] ?? null);
        });
    }

    public function adminDetalhe(string $cnpj): void
    {
        $this->executar(true, $cnpj, function (string $cnpj) {
            $det = ElaiTokensService::detalheEmpresa($cnpj, $_GET['mes'] ?? null);
            if ($det === null) {
                return ['__status' => 404, 'erro' => 'Empresa sem registro no EL AI'];
            }
            return $det;
        });
    }

    public function adminHistorico(string $cnpj): void
    {
        $this->executar(true, $cnpj, function (string $cnpj) {
            $func = $_GET['funcionario'] ?? '';
            return ElaiTokensService::historico(
                $cnpj,
                $_GET['mes'] ?? null,
                is_numeric($func) ? (int) $func : null,
                $_GET['tipo'] ?? null,
                $_GET['busca'] ?? null,
                (int) ($_GET['pagina'] ?? 1)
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
            if (!preg_match('/^[0-9A-Z]{14}$/', $cnpj)) {
                self::falha('CNPJ inválido (14 dígitos ou letras, sem pontuação)', 400);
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
