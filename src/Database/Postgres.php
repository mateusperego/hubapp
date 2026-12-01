<?php

namespace HubApp\Database;

use HubApp\Helpers\EnvHelper;
use PDO;

/**
 * Conexão com o Postgres do Jelastic.
 *
 * Hoje só o controle de tokens do EL AI usa banco (o resto do hub continua em
 * arquivos sob storage/). As credenciais vêm das Variables do nó, lidas pelo
 * EnvHelper: ELAI_PG_HOST, ELAI_PG_PORT, ELAI_PG_DB, ELAI_PG_USER e
 * ELAI_PG_PASSWORD. Uma conexão por requisição, aberta só quando alguém pede.
 *
 * Precisa da extensão pdo_pgsql no PHP do nó (conferir com `php -m`).
 */
class Postgres
{
    /** @var PDO|null */
    private static $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5',
            EnvHelper::required('ELAI_PG_HOST'),
            EnvHelper::get('ELAI_PG_PORT', '5432'),
            EnvHelper::required('ELAI_PG_DB')
        );

        $pdo = new PDO($dsn, EnvHelper::required('ELAI_PG_USER'), EnvHelper::required('ELAI_PG_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // O ciclo do saldo é o mês civil de Brasília: date_trunc e now() têm de
        // falar o mesmo fuso que o cliente.
        $pdo->exec("SET TIME ZONE 'America/Sao_Paulo'");

        self::$pdo = $pdo;
        return $pdo;
    }
}
