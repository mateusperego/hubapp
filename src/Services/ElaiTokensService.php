<?php

namespace HubApp\Services;

use DateInterval;
use DateTime;
use DateTimeZone;
use HubApp\Database\Postgres;
use HubApp\Helpers\EnvHelper;
use InvalidArgumentException;
use PDO;

/**
 * Controle de tokens do EL AI (ERP Administrador). Contrato em docs/elai-tokens.md.
 *
 * Regras:
 * - Saldo MENSAL ÚNICO por empresa (CNPJ do local logado), renovado no dia 1º
 *   no fuso America/Sao_Paulo. limite_mensal NULL = sem limite.
 * - Situação: desativada (ia_ativa = false) > semLimite > esgotado (>= 100%)
 *   > alerta (>= 80%) > ok.
 * - Cada uso entra em elai_uso (idempotente pelo uuid gerado no cliente) e
 *   soma em elai_consumo_mes na mesma transação. O uso conta no mês da data
 *   do cliente: um item que ficou na fila e chegou no dia 1º conta no mês
 *   em que foi gasto.
 * - A empresa nasce sozinha no primeiro uso com limite ELAI_LIMITE_PADRAO
 *   (vazio = sem limite), ou pelo HelpDesk (salvarEmpresa).
 */
class ElaiTokensService
{
    public const TIPOS = ['conversa', 'relatorio', 'painel', 'assistente'];
    public const ALERTA_PERCENTUAL = 80;
    public const HISTORICO_POR_PAGINA = 200;
    /**
     * Teto de tokens de UM uso (soma de entrada, saida e cache). A chave do
     * app e embutida no executavel (publica na pratica): sem teto, uma unica
     * chamada falsa esgotaria o saldo de qualquer empresa.
     *
     * O maior turno legitimo e um relatorio: ate 12 voltas de ferramenta
     * (MAX_ITERACOES_RELATORIO) mais continuacoes, cada volta relendo o
     * prompt inteiro do cache (ate ~200 mil tokens de contexto), ou seja
     * ~3 milhoes no pior caso. O teto fica acima disso e NAO recusa: o uso e
     * gravado cortado no teto, com tipo_erro = 'teto' (aparece no historico
     * do HelpDesk). Recusar faria o cliente descartar consumo real.
     */
    public const TETO_TOKENS_USO = 5000000;
    public const TIPO_ERRO_TETO = 'teto';
    private const MAX_INT32 = 2147483647;
    private const FUSO = 'America/Sao_Paulo';

    /* =====================================================================
     * Cliente (EL AI)
     * ===================================================================== */

    /**
     * Situação do saldo do mês atual, para travar ou liberar a IA.
     * Empresa que o hub ainda não conhece é REGISTRADA aqui com a IA
     * DESLIGADA: aparece no HelpDesk e só usa o EL AI depois de liberada lá.
     */
    public static function cota(string $cnpj, string $nome = ''): array
    {
        $db = Postgres::pdo();
        self::registrarEmpresa($db, $cnpj, $nome);
        $empresa = self::empresa($db, $cnpj);
        $comp = self::competenciaAtual();

        $st = $db->prepare('SELECT total FROM elai_consumo_mes WHERE cnpj = :c AND competencia = :m');
        $st->execute([':c' => $cnpj, ':m' => $comp]);
        $usado = (int) ($st->fetchColumn() ?: 0);

        return self::montarCota($empresa, $usado, $comp);
    }

    /**
     * Registra um uso (ou um lote {"itens": [...]}) e devolve a cota
     * atualizada. Itens repetidos (mesmo uuid) são ignorados.
     */
    public static function registrarUso(string $cnpj, array $corpo): array
    {
        $itens = isset($corpo['itens']) && is_array($corpo['itens']) ? $corpo['itens'] : [$corpo];
        if (count($itens) === 0) {
            throw new InvalidArgumentException('Nenhum uso informado');
        }
        if (count($itens) > 500) {
            throw new InvalidArgumentException('Lote acima de 500 usos');
        }

        // Valida o lote INTEIRO antes de gravar qualquer item: um item inválido
        // no meio não pode deixar os anteriores somados com resposta 400 (o
        // cliente descarta o lote recusado e não saberia o que entrou).
        $normalizados = [];
        foreach ($itens as $i => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Uso inválido no lote (item ' . ($i + 1) . ')');
            }
            try {
                $normalizados[] = self::normalizarUso($item);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException(
                    count($itens) > 1 ? $e->getMessage() . ' (item ' . ($i + 1) . ' do lote)' : $e->getMessage()
                );
            }
        }

        // Falha de banco aqui é 500: o cliente reenvia e o uuid evita somar duas vezes.
        $db = Postgres::pdo();
        $gravados = 0;
        $repetidos = 0;
        foreach ($normalizados as $uso) {
            if (self::gravarUso($db, $cnpj, $uso)) {
                $gravados++;
            } else {
                $repetidos++;
            }
        }

        $cota = self::cota($cnpj);
        $cota['gravados'] = $gravados;
        $cota['repetidos'] = $repetidos;
        return $cota;
    }

    /** Dados do diálogo "Meu consumo do EL AI" para um funcionário. */
    public static function consumoUsuario(string $cnpj, int $funcionario): array
    {
        $db = Postgres::pdo();
        $cota = self::cota($cnpj);
        $comp = self::competenciaAtual();
        [$ini, $fim] = self::intervaloMes($comp);

        $st = $db->prepare(
            'SELECT tipo, COUNT(*) AS qtd, COALESCE(SUM(tokens_total), 0) AS tokens
               FROM elai_uso
              WHERE cnpj = :c AND funcionario = :f AND data_hora >= :i AND data_hora < :e
              GROUP BY tipo'
        );
        $st->execute([':c' => $cnpj, ':f' => $funcionario, ':i' => $ini, ':e' => $fim]);
        $porTipo = [];
        foreach ($st->fetchAll() as $l) {
            $porTipo[$l['tipo']] = ['tokens' => (int) $l['tokens'], 'qtd' => (int) $l['qtd']];
        }

        $voceTokens = 0;
        $voceUsos = 0;
        $porUso = [];
        foreach (self::TIPOS as $t) {
            $v = $porTipo[$t] ?? ['tokens' => 0, 'qtd' => 0];
            $voceTokens += $v['tokens'];
            $voceUsos += $v['qtd'];
            $porUso[] = ['tipo' => $t, 'tokens' => $v['tokens'], 'qtd' => $v['qtd']];
        }

        $st = $db->prepare(
            "SELECT CAST(uuid AS varchar(36)) AS uuid,
                    to_char(data_hora, 'YYYY-MM-DD HH24:MI:SS') AS data_hora, tipo, tokens_total
               FROM elai_uso
              WHERE cnpj = :c AND funcionario = :f
              ORDER BY data_hora DESC
              LIMIT 5"
        );
        $st->execute([':c' => $cnpj, ':f' => $funcionario]);
        $ultimos = [];
        foreach ($st->fetchAll() as $l) {
            // Sem o texto da pergunta: esta rota aceita a chave do app (embutida
            // no executavel). O EL AI completa o texto com o registro local
            // dele, pelo uuid (uELAI_Tokens). O texto so sai nas rotas admin.
            $ultimos[] = [
                'uuid' => $l['uuid'],
                'dataHora' => $l['data_hora'],
                'tipo' => $l['tipo'],
                'tokens' => (int) $l['tokens_total'],
            ];
        }

        $hoje = self::hoje();
        $renova = new DateTime($cota['renovaEm'], new DateTimeZone(self::FUSO));

        return $cota + [
            'diasRestantes' => (int) $hoje->diff($renova)->days,
            'voce' => ['tokens' => $voceTokens, 'usos' => $voceUsos],
            'outros' => ['tokens' => max(0, $cota['usadoEmpresa'] - $voceTokens)],
            'porUso' => $porUso,
            'ultimos' => $ultimos,
            'atualizadoEm' => self::agora()->format('Y-m-d H:i:s'),
        ];
    }

    /* =====================================================================
     * HelpDesk
     * ===================================================================== */

    /** Grade da esquerda: todas as empresas com o consumo do mês pedido. */
    public static function listarEmpresas(?string $mes): array
    {
        $db = Postgres::pdo();
        $comp = self::competencia($mes);
        $atual = $comp === self::competenciaAtual();

        $st = $db->prepare(
            "SELECT e.cnpj, e.nome, e.cliente_id, e.ia_ativa, e.limite_mensal, e.plano,
                    to_char(e.ultimo_uso_em, 'YYYY-MM-DD HH24:MI:SS') AS ultimo_uso_em,
                    c.cnpj AS tem_mes, c.limite AS limite_mes, COALESCE(c.total, 0) AS total,
                    COALESCE(c.usos, 0) AS usos,
                    to_char(c.esgotou_em, 'YYYY-MM-DD HH24:MI:SS') AS esgotou_em
               FROM elai_empresa e
               LEFT JOIN elai_consumo_mes c ON c.cnpj = e.cnpj AND c.competencia = :m
              ORDER BY e.nome, e.cnpj"
        );
        $st->execute([':m' => $comp]);

        $lista = [];
        foreach ($st->fetchAll() as $l) {
            // Mês atual: vale o limite de agora (o HelpDesk acabou de mudar).
            // Mês passado: o limite que valia naquele mês (NULL na linha do mês
            // = estava sem limite). Só sem linha do mês cai no limite de agora.
            $limite = $atual || $l['tem_mes'] === null ? $l['limite_mensal'] : $l['limite_mes'];
            $limite = $limite === null ? null : (int) $limite;
            $total = (int) $l['total'];
            $lista[] = [
                'cnpj' => $l['cnpj'],
                'nome' => (string) $l['nome'],
                'clienteId' => $l['cliente_id'] === null ? null : (int) $l['cliente_id'],
                'iaAtiva' => self::bool($l['ia_ativa']),
                'plano' => $l['plano'],
                'limite' => $limite,
                'usado' => $total,
                'usos' => (int) $l['usos'],
                'percentual' => self::percentual($total, $limite),
                'situacao' => self::situacao(self::bool($l['ia_ativa']), $limite, $total),
                'ultimoUsoEm' => $l['ultimo_uso_em'],
                'esgotouEm' => $l['esgotou_em'],
            ];
        }

        // limitePadrao: o que uma empresa ainda sem registro recebe no 1o uso.
        // planos: o combo "Plano" do HelpDesk (o financeiro escolhe, nao digita milhoes).
        return ['mes' => substr($comp, 0, 7), 'limitePadrao' => self::limitePadrao(),
                'planos' => self::planos($db), 'empresas' => $lista];
    }

    /** Cabeçalho, cards, consumo por tipo e por usuário de uma empresa. */
    public static function detalheEmpresa(string $cnpj, ?string $mes): ?array
    {
        $db = Postgres::pdo();
        $empresa = self::empresa($db, $cnpj, false);
        if ($empresa === null) {
            return null;
        }
        $comp = self::competencia($mes);
        $atual = $comp === self::competenciaAtual();
        [$ini, $fim] = self::intervaloMes($comp);

        $st = $db->prepare('SELECT * FROM elai_consumo_mes WHERE cnpj = :c AND competencia = :m');
        $st->execute([':c' => $cnpj, ':m' => $comp]);
        $mesRow = $st->fetch() ?: null;

        // Mês passado com linha: vale o limite daquele mês, inclusive NULL
        // (estava sem limite). Mês atual ou sem linha: o limite de agora.
        if ($atual || $mesRow === null) {
            $limite = $empresa['limite_mensal'];
        } else {
            $limite = $mesRow['limite'] === null ? null : (int) $mesRow['limite'];
        }
        $total = $mesRow ? (int) $mesRow['total'] : 0;

        $porTipo = [];
        foreach (self::TIPOS as $t) {
            $porTipo[] = [
                'tipo' => $t,
                'tokens' => $mesRow ? (int) $mesRow['total_' . $t] : 0,
                'qtd' => $mesRow ? (int) $mesRow['qtd_' . $t] : 0,
            ];
        }

        $st = $db->prepare(
            "SELECT funcionario, MAX(usuario) AS usuario, COUNT(*) AS usos,
                    COALESCE(SUM(tokens_total), 0) AS tokens,
                    to_char(MAX(data_hora), 'YYYY-MM-DD HH24:MI:SS') AS ultimo
               FROM elai_uso
              WHERE cnpj = :c AND data_hora >= :i AND data_hora < :e
              GROUP BY funcionario
              ORDER BY tokens DESC"
        );
        $st->execute([':c' => $cnpj, ':i' => $ini, ':e' => $fim]);
        $porUsuario = [];
        foreach ($st->fetchAll() as $l) {
            $porUsuario[] = [
                'funcionario' => $l['funcionario'] === null ? null : (int) $l['funcionario'],
                'usuario' => (string) $l['usuario'],
                'usos' => (int) $l['usos'],
                'tokens' => (int) $l['tokens'],
                'ultimoUso' => $l['ultimo'],
            ];
        }

        $st = $db->prepare(
            "SELECT to_char(data_hora, 'YYYY-MM-DD HH24:MI:SS') AS data_hora, usuario
               FROM elai_uso
              WHERE cnpj = :c AND data_hora >= :i AND data_hora < :e
              ORDER BY data_hora DESC LIMIT 1"
        );
        $st->execute([':c' => $cnpj, ':i' => $ini, ':e' => $fim]);
        $ultimo = $st->fetch() ?: null;

        // Ritmo: média por dia decorrido e quando o saldo acaba nesse ritmo.
        $inicio = new DateTime($ini, new DateTimeZone(self::FUSO));
        $renova = new DateTime($fim, new DateTimeZone(self::FUSO));
        $hoje = self::hoje();
        $dias = $atual ? (int) $hoje->format('j') : (int) $inicio->format('t');
        $media = $dias > 0 ? (int) round($total / $dias) : 0;
        $acabaEm = null;
        if ($atual && $limite !== null && $media > 0) {
            $restante = max(0, $limite - $total);
            $diasAte = (int) ceil($restante / $media);
            $data = (clone $hoje)->add(new DateInterval('P' . $diasAte . 'D'));
            if ($data < $renova) {
                $acabaEm = $data->format('Y-m-d');
            }
        }

        return [
            'cnpj' => $cnpj,
            'nome' => (string) $empresa['nome'],
            'clienteId' => $empresa['cliente_id'],
            'plano' => $empresa['plano'],
            'iaAtiva' => $empresa['ia_ativa'],
            'limiteMensal' => $empresa['limite_mensal'],
            'alteradoPor' => $empresa['alterado_por'],
            'alteradoEm' => $empresa['alterado_em'],
            'mes' => substr($comp, 0, 7),
            'mesAtual' => $atual,
            'limite' => $limite,
            'usado' => $total,
            'usos' => $mesRow ? (int) $mesRow['usos'] : 0,
            'restante' => $limite === null ? null : max(0, $limite - $total),
            'percentual' => self::percentual($total, $limite),
            'situacao' => self::situacao($empresa['ia_ativa'], $limite, $total),
            'renovaEm' => $renova->format('Y-m-d'),
            'esgotouEm' => $mesRow && $mesRow['esgotou_em'] !== null
                ? (new DateTime($mesRow['esgotou_em']))->setTimezone(new DateTimeZone(self::FUSO))->format('Y-m-d H:i:s')
                : null,
            'porTipo' => $porTipo,
            'porUsuario' => $porUsuario,
            'usuariosNoMes' => count($porUsuario),
            'ritmo' => [
                'mediaDia' => $media,
                'dias' => $dias,
                'acabaEm' => $acabaEm,
                'mesEncerrado' => !$atual,
            ],
            'ultimoUso' => $ultimo ? ['dataHora' => $ultimo['data_hora'], 'usuario' => $ultimo['usuario']] : null,
            'atualizadoEm' => self::agora()->format('Y-m-d H:i:s'),
        ];
    }

    /** Aba "Histórico de uso": 200 linhas por página, mais recentes primeiro. */
    public static function historico(string $cnpj, ?string $mes, ?int $funcionario, ?string $tipo,
                                     ?string $busca, int $pagina): array
    {
        $db = Postgres::pdo();
        $comp = self::competencia($mes);
        [$ini, $fim] = self::intervaloMes($comp);

        $where = 'cnpj = :c AND data_hora >= :i AND data_hora < :e';
        $par = [':c' => $cnpj, ':i' => $ini, ':e' => $fim];
        if ($funcionario !== null) {
            $where .= ' AND funcionario = :f';
            $par[':f'] = $funcionario;
        }
        if ($tipo !== null && $tipo !== '') {
            if (!in_array($tipo, self::TIPOS, true)) {
                throw new InvalidArgumentException('Tipo de uso inválido');
            }
            $where .= ' AND tipo = :t';
            $par[':t'] = $tipo;
        }
        if ($busca !== null && trim($busca) !== '') {
            $where .= " AND pergunta ILIKE :b ESCAPE '!'";
            $par[':b'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($busca)) . '%';
        }

        $st = $db->prepare("SELECT COUNT(*) FROM elai_uso WHERE $where");
        $st->execute($par);
        $total = (int) $st->fetchColumn();

        $pagina = min(max(1, $pagina), 100000);
        $st = $db->prepare(
            "SELECT id, to_char(data_hora, 'YYYY-MM-DD HH24:MI:SS') AS data_hora, funcionario, usuario,
                    tipo, origem, pergunta, resposta, sql, intencao, tokens_entrada, tokens_saida,
                    cache_leitura, cache_escrita, tokens_total, tempo_ms, ok, tipo_erro, id_assistente
               FROM elai_uso
              WHERE $where
              ORDER BY data_hora DESC, id DESC
              LIMIT " . self::HISTORICO_POR_PAGINA . ' OFFSET ' . (($pagina - 1) * self::HISTORICO_POR_PAGINA)
        );
        $st->execute($par);

        $itens = [];
        foreach ($st->fetchAll() as $l) {
            $itens[] = [
                'id' => (int) $l['id'],
                'dataHora' => $l['data_hora'],
                'funcionario' => $l['funcionario'] === null ? null : (int) $l['funcionario'],
                'usuario' => (string) $l['usuario'],
                'tipo' => $l['tipo'],
                'origem' => (string) $l['origem'],
                'pergunta' => (string) $l['pergunta'],
                'resposta' => (string) $l['resposta'],
                'sql' => (string) $l['sql'],
                'intencao' => (string) $l['intencao'],
                'tokensEntrada' => (int) $l['tokens_entrada'],
                'tokensSaida' => (int) $l['tokens_saida'],
                'cacheLeitura' => (int) $l['cache_leitura'],
                'cacheEscrita' => (int) $l['cache_escrita'],
                'tokens' => (int) $l['tokens_total'],
                'tempoMs' => $l['tempo_ms'] === null ? null : (int) $l['tempo_ms'],
                'ok' => self::bool($l['ok']),
                'tipoErro' => (string) $l['tipo_erro'],
                'idAssistente' => $l['id_assistente'] === null ? null : (int) $l['id_assistente'],
            ];
        }

        return [
            'mes' => substr($comp, 0, 7),
            'total' => $total,
            'pagina' => $pagina,
            'porPagina' => self::HISTORICO_POR_PAGINA,
            'itens' => $itens,
        ];
    }

    /** Aba "Meses anteriores": os últimos 12 meses com consumo. */
    public static function meses(string $cnpj): array
    {
        $db = Postgres::pdo();
        $st = $db->prepare(
            "SELECT to_char(competencia, 'YYYY-MM') AS mes, limite, total, usos,
                    to_char(esgotou_em, 'YYYY-MM-DD HH24:MI:SS') AS esgotou_em
               FROM elai_consumo_mes
              WHERE cnpj = :c
              ORDER BY competencia DESC
              LIMIT 12"
        );
        $st->execute([':c' => $cnpj]);
        $lista = [];
        foreach ($st->fetchAll() as $l) {
            $limite = $l['limite'] === null ? null : (int) $l['limite'];
            $lista[] = [
                'mes' => $l['mes'],
                'limite' => $limite,
                'usado' => (int) $l['total'],
                'usos' => (int) $l['usos'],
                'percentual' => self::percentual((int) $l['total'], $limite),
                'esgotouEm' => $l['esgotou_em'],
            ];
        }
        return ['meses' => $lista];
    }

    /**
     * Grava limite e chave "IA ativa" (HelpDesk). Cria a empresa se ela ainda
     * não usou a IA. Cada mudança vai para elai_empresa_log.
     */
    public static function salvarEmpresa(string $cnpj, array $dados): array
    {
        if (!array_key_exists('limiteMensal', $dados) || !array_key_exists('iaAtiva', $dados)) {
            throw new InvalidArgumentException('Informe limiteMensal (número ou null) e iaAtiva');
        }
        $limite = $dados['limiteMensal'];
        if ($limite !== null) {
            if (!is_numeric($limite) || (int) $limite < 0) {
                throw new InvalidArgumentException('limiteMensal inválido');
            }
            $limite = (int) $limite;
        }
        // plano: codigo de elai_plano (o limite sai dele e limiteMensal e ignorado)
        // ou null/ausente = personalizado (vale limiteMensal, inclusive null = sem limite).
        $plano = $dados['plano'] ?? null;
        if ($plano !== null && (!is_string($plano) || trim($plano) === '')) {
            throw new InvalidArgumentException('plano inválido (código do plano ou null)');
        }
        // null e '' viram false no filter_var: um HelpDesk com bug desligaria a IA.
        $bruto = $dados['iaAtiva'];
        if ($bruto === null || is_array($bruto) || (is_string($bruto) && trim($bruto) === '')) {
            throw new InvalidArgumentException('iaAtiva inválido (informe true ou false)');
        }
        $ativa = filter_var($bruto, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($ativa === null) {
            throw new InvalidArgumentException('iaAtiva inválido');
        }
        $usuario = self::corta((string) ($dados['usuario'] ?? ''), 60);
        $clienteId = isset($dados['clienteId']) && is_numeric($dados['clienteId'])
            && (int) $dados['clienteId'] > 0 && (int) $dados['clienteId'] <= self::MAX_INT32
            ? (int) $dados['clienteId'] : null;
        $nome = self::corta(trim((string) ($dados['nome'] ?? '')), 120);

        $db = Postgres::pdo();
        if ($plano !== null) {
            $st = $db->prepare('SELECT tokens_mes FROM elai_plano WHERE codigo = :p AND ativo');
            $st->execute([':p' => trim($plano)]);
            $tok = $st->fetchColumn();
            if ($tok === false) {
                throw new InvalidArgumentException('Plano não encontrado ou inativo: ' . $plano);
            }
            $plano = trim($plano);
            $limite = (int) $tok;
        }
        $db->beginTransaction();
        try {
            $st = $db->prepare(
                'INSERT INTO elai_empresa (cnpj, nome, cliente_id, ia_ativa, limite_mensal)
                 VALUES (:c, :n, :cli, false, :l)
                 ON CONFLICT (cnpj) DO NOTHING'
            );
            $st->bindValue(':c', $cnpj);
            $st->bindValue(':n', $nome !== '' ? $nome : null);
            $st->bindValue(':cli', $clienteId, $clienteId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':l', self::limitePadrao(), self::limitePadrao() === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->execute();

            $st = $db->prepare('SELECT ia_ativa, limite_mensal, plano FROM elai_empresa WHERE cnpj = :c FOR UPDATE');
            $st->execute([':c' => $cnpj]);
            $antes = $st->fetch();
            $ativaAntes = self::bool($antes['ia_ativa']);
            $limiteAntes = $antes['limite_mensal'] === null ? null : (int) $antes['limite_mensal'];
            $planoAntes = $antes['plano'];

            $log = $db->prepare(
                'INSERT INTO elai_empresa_log (cnpj, campo, valor_anterior, valor_novo, usuario)
                 VALUES (:c, :campo, :a, :n, :u)'
            );
            if ($limiteAntes !== $limite) {
                $log->execute([
                    ':c' => $cnpj, ':campo' => 'limite', ':u' => $usuario,
                    ':a' => $limiteAntes === null ? 'sem limite' : (string) $limiteAntes,
                    ':n' => $limite === null ? 'sem limite' : (string) $limite,
                ]);
            }
            if ($planoAntes !== $plano) {
                $log->execute([
                    ':c' => $cnpj, ':campo' => 'plano', ':u' => $usuario,
                    ':a' => $planoAntes === null ? 'personalizado' : (string) $planoAntes,
                    ':n' => $plano === null ? 'personalizado' : (string) $plano,
                ]);
            }
            if ($ativaAntes !== $ativa) {
                $log->execute([
                    ':c' => $cnpj, ':campo' => 'ia_ativa', ':u' => $usuario,
                    ':a' => $ativaAntes ? 'ativa' : 'desligada',
                    ':n' => $ativa ? 'ativa' : 'desligada',
                ]);
            }

            $st = $db->prepare(
                'UPDATE elai_empresa
                    SET ia_ativa = :a, limite_mensal = :l, plano = :pl, alterado_por = :u, alterado_em = now(),
                        cliente_id = COALESCE(:cli, cliente_id),
                        nome = COALESCE(:n, nome)
                  WHERE cnpj = :c'
            );
            $st->bindValue(':a', $ativa, PDO::PARAM_BOOL);
            $st->bindValue(':l', $limite, $limite === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':pl', $plano, $plano === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            $st->bindValue(':u', $usuario);
            $st->bindValue(':cli', $clienteId, $clienteId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':n', $nome !== '' ? $nome : null);
            $st->bindValue(':c', $cnpj);
            $st->execute();

            // O mês corrente passa a valer o limite novo (inclusive para o
            // "esgotou em" e para a aba Meses anteriores).
            $st = $db->prepare(
                'UPDATE elai_consumo_mes
                    SET limite = :l,
                        esgotou_em = CASE WHEN CAST(:l2 AS bigint) IS NOT NULL AND total >= CAST(:l3 AS bigint)
                                          THEN COALESCE(esgotou_em, now()) ELSE NULL END
                  WHERE cnpj = :c AND competencia = :m'
            );
            foreach ([':l', ':l2', ':l3'] as $p) {
                $st->bindValue($p, $limite, $limite === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            }
            $st->bindValue(':c', $cnpj);
            $st->bindValue(':m', self::competenciaAtual());
            $st->execute();

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return self::detalheEmpresa($cnpj, null);
    }

    /* =====================================================================
     * Internos
     * ===================================================================== */

    /** Valida e normaliza um uso vindo do cliente. */
    private static function normalizarUso(array $u): array
    {
        $uuid = strtolower(trim((string) ($u['uuid'] ?? '')));
        $uuid = trim($uuid, '{}');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
            throw new InvalidArgumentException('uuid inválido');
        }
        $tipo = (string) ($u['tipo'] ?? '');
        if (!in_array($tipo, self::TIPOS, true)) {
            throw new InvalidArgumentException('tipo inválido (conversa, relatorio, painel ou assistente)');
        }

        $int = function ($v): int {
            return is_numeric($v) ? max(0, (int) $v) : 0;
        };
        $entrada = $int($u['tokensEntrada'] ?? 0);
        $saida = $int($u['tokensSaida'] ?? 0);
        $leitura = $int($u['cacheLeitura'] ?? 0);
        $escrita = $int($u['cacheEscrita'] ?? 0);
        $tipoErro = self::corta((string) ($u['tipoErro'] ?? ''), 20);
        // Acima do teto: grava cortado (proporcional entre os 4 campos) e marca.
        $soma = $entrada + $saida + $leitura + $escrita;
        if ($soma > self::TETO_TOKENS_USO) {
            $fator = self::TETO_TOKENS_USO / $soma;
            $entrada = (int) floor($entrada * $fator);
            $saida = (int) floor($saida * $fator);
            $escrita = (int) floor($escrita * $fator);
            $leitura = self::TETO_TOKENS_USO - $entrada - $saida - $escrita;
            $tipoErro = self::TIPO_ERRO_TETO;
            error_log(sprintf('[elai] uso %s acima do teto: %d tokens enviados, gravado %d',
                $uuid, $soma, self::TETO_TOKENS_USO));
        }
        // Colunas integer (funcionario, tempo, assistente): fora da faixa vira nulo.
        $int32 = function ($v): ?int {
            return is_numeric($v) && (int) $v >= 0 && (int) $v <= self::MAX_INT32 ? (int) $v : null;
        };

        // Data do cliente; inválida ou mais de 10 min no futuro vira agora (relógio
        // adiantado na virada do mês jogaria o uso na competência seguinte).
        // Antiga demais (antes do mês anterior ou mais de 35 dias; a fila do
        // cliente descarta com 30) é relógio atrasado na máquina: vira agora e
        // vai para o log como suspeita, para o consumo cair no mês certo.
        $agora = self::agora();
        $data = $agora;
        if (!empty($u['dataHora'])) {
            try {
                $d = new DateTime((string) $u['dataHora'], new DateTimeZone(self::FUSO));
                $inicioMesAnterior = (clone $agora)->modify('first day of previous month')->setTime(0, 0, 0);
                $limiteAntigo = $agora->getTimestamp() - 35 * 86400;
                if ($d->getTimestamp() > $agora->getTimestamp() + 600) {
                    $data = $agora;
                } elseif ($d < $inicioMesAnterior || $d->getTimestamp() < $limiteAntigo) {
                    error_log(sprintf('[elai] uso %s com data suspeita (%s, relógio da máquina atrasado?): gravado com a data do hub',
                        $uuid, $d->format('Y-m-d H:i:sP')));
                    $data = $agora;
                } else {
                    $data = $d;
                }
            } catch (\Exception $e) {
                $data = $agora;
            }
        }

        return [
            'uuid' => $uuid,
            'funcionario' => $int32($u['funcionario'] ?? null),
            'usuario' => self::corta((string) ($u['usuario'] ?? ''), 60),
            'dataHora' => $data->format('Y-m-d H:i:sP'),
            'tipo' => $tipo,
            'origem' => self::corta((string) ($u['origem'] ?? ''), 120),
            'pergunta' => self::corta((string) ($u['pergunta'] ?? ''), 20000),
            'resposta' => self::corta((string) ($u['resposta'] ?? ''), 8192),
            'sql' => self::corta((string) ($u['sql'] ?? ''), 20000),
            'intencao' => self::corta((string) ($u['intencao'] ?? ''), 200),
            'tokensEntrada' => $entrada,
            'tokensSaida' => $saida,
            'cacheLeitura' => $leitura,
            'cacheEscrita' => $escrita,
            'tokensTotal' => $entrada + $saida + $leitura + $escrita,
            'tempoMs' => $int32($u['tempoMs'] ?? null),
            'ok' => !isset($u['ok']) || filter_var($u['ok'], FILTER_VALIDATE_BOOLEAN),
            'tipoErro' => $tipoErro,
            'idAssistente' => ($int32($u['idAssistente'] ?? null) ?: null),
            'versaoSistema' => self::corta((string) ($u['versaoSistema'] ?? ''), 20),
            'sessao' => self::corta((string) ($u['sessao'] ?? ''), 36),
            'nomeEmpresa' => self::corta(trim((string) ($u['nomeEmpresa'] ?? '')), 120),
        ];
    }

    /** Insere o uso e soma no mês, numa transação. False = uuid repetido. */
    private static function gravarUso(PDO $db, string $cnpj, array $u): bool
    {
        $db->beginTransaction();
        try {
            // Uso de empresa ainda sem registro (ex.: fila de antes do registro):
            // entra com a IA desligada, como em registrarEmpresa.
            $st = $db->prepare(
                'INSERT INTO elai_empresa (cnpj, nome, ia_ativa, limite_mensal, ultimo_uso_em)
                 VALUES (:c, :n, false, :l, now())
                 ON CONFLICT (cnpj) DO UPDATE
                    SET ultimo_uso_em = now(),
                        nome = COALESCE(elai_empresa.nome, EXCLUDED.nome)'
            );
            $padrao = self::limitePadrao();
            $st->bindValue(':c', $cnpj);
            $st->bindValue(':n', $u['nomeEmpresa'] !== '' ? $u['nomeEmpresa'] : null);
            $st->bindValue(':l', $padrao, $padrao === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->execute();

            $st = $db->prepare(
                'INSERT INTO elai_uso (uuid, cnpj, funcionario, usuario, data_hora, tipo, origem, pergunta,
                                       resposta, sql, intencao, tokens_entrada, tokens_saida, cache_leitura,
                                       cache_escrita, tokens_total, tempo_ms, ok, tipo_erro, id_assistente,
                                       versao_sistema, sessao)
                 VALUES (:uuid, :c, :f, :u, :d, :t, :o, :p, :r, :s, :i, :te, :ts, :cl, :ce, :tt, :tm, :ok, :er,
                         :ia, :v, :se)
                 ON CONFLICT (uuid) DO NOTHING
                 RETURNING id'
            );
            $st->bindValue(':uuid', $u['uuid']);
            $st->bindValue(':c', $cnpj);
            $st->bindValue(':f', $u['funcionario'], $u['funcionario'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':u', $u['usuario']);
            $st->bindValue(':d', $u['dataHora']);
            $st->bindValue(':t', $u['tipo']);
            $st->bindValue(':o', $u['origem']);
            $st->bindValue(':p', $u['pergunta']);
            $st->bindValue(':r', $u['resposta']);
            $st->bindValue(':s', $u['sql']);
            $st->bindValue(':i', $u['intencao']);
            $st->bindValue(':te', $u['tokensEntrada'], PDO::PARAM_INT);
            $st->bindValue(':ts', $u['tokensSaida'], PDO::PARAM_INT);
            $st->bindValue(':cl', $u['cacheLeitura'], PDO::PARAM_INT);
            $st->bindValue(':ce', $u['cacheEscrita'], PDO::PARAM_INT);
            $st->bindValue(':tt', $u['tokensTotal'], PDO::PARAM_INT);
            $st->bindValue(':tm', $u['tempoMs'], $u['tempoMs'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':ok', $u['ok'], PDO::PARAM_BOOL);
            $st->bindValue(':er', $u['tipoErro']);
            $st->bindValue(':ia', $u['idAssistente'], $u['idAssistente'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':v', $u['versaoSistema']);
            $st->bindValue(':se', $u['sessao']);
            $st->execute();

            if ($st->fetchColumn() === false) {
                // Mesmo uuid já gravado (reenvio da fila): não soma de novo.
                $db->commit();
                return false;
            }

            // $u['tipo'] já foi validado contra TIPOS: as colunas são seguras.
            $colTotal = 'total_' . $u['tipo'];
            $colQtd = 'qtd_' . $u['tipo'];
            $st = $db->prepare(
                "INSERT INTO elai_consumo_mes (cnpj, competencia, limite, total, usos, $colTotal, $colQtd)
                 SELECT e.cnpj, date_trunc('month', CAST(:d AS timestamptz))::date, e.limite_mensal, :tt, 1, :tt2, 1
                   FROM elai_empresa e WHERE e.cnpj = :c
                 ON CONFLICT (cnpj, competencia) DO UPDATE
                    SET total = elai_consumo_mes.total + EXCLUDED.total,
                        usos = elai_consumo_mes.usos + 1,
                        $colTotal = elai_consumo_mes.$colTotal + EXCLUDED.$colTotal,
                        $colQtd = elai_consumo_mes.$colQtd + 1"
            );
            $st->bindValue(':d', $u['dataHora']);
            $st->bindValue(':tt', $u['tokensTotal'], PDO::PARAM_INT);
            $st->bindValue(':tt2', $u['tokensTotal'], PDO::PARAM_INT);
            $st->bindValue(':c', $cnpj);
            $st->execute();

            $st = $db->prepare(
                "UPDATE elai_consumo_mes
                    SET esgotou_em = LEAST(now(), (competencia + INTERVAL '1 month') - INTERVAL '1 second')
                  WHERE cnpj = :c AND competencia = date_trunc('month', CAST(:d AS timestamptz))::date
                    AND esgotou_em IS NULL AND limite IS NOT NULL AND total >= limite"
            );
            $st->execute([':c' => $cnpj, ':d' => $u['dataHora']]);

            $db->commit();
            return true;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /**
     * Empresa do banco, ou os valores padrão se ela ainda não existe
     * ($padraoSeFaltar = false devolve null nesse caso).
     */
    /**
     * Registra a empresa no 1o contato do EL AI: IA DESLIGADA (a EL libera no
     * HelpDesk) e limite padrão. Já registrada: só completa o nome vazio.
     */
    private static function registrarEmpresa(PDO $db, string $cnpj, string $nome): void
    {
        $nome = self::corta(trim($nome), 120);
        $padrao = self::limitePadrao();
        $st = $db->prepare(
            'INSERT INTO elai_empresa (cnpj, nome, ia_ativa, limite_mensal)
             VALUES (:c, :n, false, :l)
             ON CONFLICT (cnpj) DO UPDATE
                SET nome = EXCLUDED.nome
              WHERE (elai_empresa.nome IS NULL OR elai_empresa.nome = \'\') AND EXCLUDED.nome IS NOT NULL'
        );
        $st->bindValue(':c', $cnpj);
        $st->bindValue(':n', $nome !== '' ? $nome : null, $nome !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $st->bindValue(':l', $padrao, $padrao === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $st->execute();
    }

    private static function empresa(PDO $db, string $cnpj, bool $padraoSeFaltar = true): ?array
    {
        $st = $db->prepare(
            "SELECT cnpj, nome, cliente_id, ia_ativa, limite_mensal, plano, alterado_por,
                    to_char(alterado_em, 'YYYY-MM-DD HH24:MI:SS') AS alterado_em
               FROM elai_empresa WHERE cnpj = :c"
        );
        $st->execute([':c' => $cnpj]);
        $l = $st->fetch();
        if ($l === false) {
            if (!$padraoSeFaltar) {
                return null;
            }
            return [
                'cnpj' => $cnpj, 'nome' => '', 'cliente_id' => null, 'ia_ativa' => false, 'plano' => null,
                'limite_mensal' => self::limitePadrao(), 'alterado_por' => null, 'alterado_em' => null,
            ];
        }
        $l['ia_ativa'] = self::bool($l['ia_ativa']);
        $l['limite_mensal'] = $l['limite_mensal'] === null ? null : (int) $l['limite_mensal'];
        $l['cliente_id'] = $l['cliente_id'] === null ? null : (int) $l['cliente_id'];
        return $l;
    }

    private static function montarCota(array $empresa, int $usado, string $comp): array
    {
        $limite = $empresa['limite_mensal'];
        [, $fim] = self::intervaloMes($comp);
        return [
            'situacao' => self::situacao($empresa['ia_ativa'], $limite, $usado),
            'iaAtiva' => $empresa['ia_ativa'],
            'limite' => $limite,
            'usadoEmpresa' => $usado,
            'restante' => $limite === null ? null : max(0, $limite - $usado),
            'percentual' => self::percentual($usado, $limite),
            'mes' => substr($comp, 0, 7),
            'renovaEm' => substr($fim, 0, 10),
        ];
    }

    public static function situacao(bool $ativa, ?int $limite, int $usado): string
    {
        if (!$ativa) {
            return 'desativada';
        }
        if ($limite === null) {
            return 'semLimite';
        }
        if ($usado >= $limite) {
            return 'esgotado';
        }
        if ($usado * 100 >= $limite * self::ALERTA_PERCENTUAL) {
            return 'alerta';
        }
        return 'ok';
    }

    private static function percentual(int $usado, ?int $limite): ?float
    {
        if ($limite === null) {
            return null;
        }
        if ($limite <= 0) {
            return 100.0;
        }
        return round($usado * 100 / $limite, 1);
    }

    /** ELAI_LIMITE_PADRAO das Variables do nó; vazio = sem limite. */
    /** Planos ativos para o combo do HelpDesk, na ordem definida. */
    private static function planos(PDO $db): array
    {
        $lista = [];
        foreach ($db->query('SELECT codigo, nome, tokens_mes FROM elai_plano WHERE ativo ORDER BY ordem, nome') as $l) {
            $lista[] = ['codigo' => $l['codigo'], 'nome' => $l['nome'], 'tokensMes' => (int) $l['tokens_mes']];
        }
        return $lista;
    }

    private static function limitePadrao(): ?int
    {
        $v = EnvHelper::get('ELAI_LIMITE_PADRAO');
        return $v !== null && is_numeric($v) && (int) $v >= 0 ? (int) $v : null;
    }

    private static function agora(): DateTime
    {
        return new DateTime('now', new DateTimeZone(self::FUSO));
    }

    private static function hoje(): DateTime
    {
        return new DateTime('today', new DateTimeZone(self::FUSO));
    }

    /** Dia 1 do mês atual (Y-m-d). */
    private static function competenciaAtual(): string
    {
        return self::agora()->format('Y-m-01');
    }

    /** 'YYYY-MM' (ou null = mês atual) -> 'YYYY-MM-01'. */
    private static function competencia(?string $mes): string
    {
        if ($mes === null || $mes === '') {
            return self::competenciaAtual();
        }
        if (!preg_match('/^(\d{4})-(\d{2})$/', $mes, $m) || (int) $m[2] < 1 || (int) $m[2] > 12
            || (int) $m[1] < 2020 || (int) $m[1] > 2100) {
            throw new InvalidArgumentException('Mês inválido (use YYYY-MM)');
        }
        return $mes . '-01';
    }

    /** [início, início do mês seguinte] em 'Y-m-d H:i:sP' (fuso de Brasília). */
    private static function intervaloMes(string $comp): array
    {
        $ini = new DateTime($comp . ' 00:00:00', new DateTimeZone(self::FUSO));
        $fim = (clone $ini)->modify('first day of next month');
        return [$ini->format('Y-m-d H:i:sP'), $fim->format('Y-m-d H:i:sP')];
    }

    private static function bool($v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1' || $v === 'true';
    }

    /**
     * Corta em N caracteres sem quebrar UTF-8. Tira o NUL (\u0000 no JSON): o
     * Postgres recusa e o uso voltaria para a fila do cliente para sempre.
     */
    private static function corta(string $s, int $n): string
    {
        $s = str_replace("\0", '', $s);
        if (function_exists('mb_substr')) {
            return mb_substr($s, 0, $n, 'UTF-8');
        }
        if (function_exists('iconv_substr')) {
            $c = iconv_substr($s, 0, $n, 'UTF-8');
            return $c === false ? '' : $c;
        }
        return strlen($s) > $n ? substr($s, 0, $n) : $s;
    }
}
