<?php

namespace App\Support\Aws;

/**
 * A credencial de TODO cliente da AWS que o app cria à mão (CloudWatch, Bedrock).
 *
 * Com AWS_ACCESS_KEY_ID no .env, usa a chave — a mesma que o disco S3 já usa, lida da
 * config dele. Sem chave, devolve nada e o SDK cai na IAM role da instância.
 *
 * Existe porque, desde 2026-12-10, o servidor único de Mumbai roda com chave no .env (a
 * role `crm-v2-app` quebrou depois da suspensão da conta). O S3 funcionou na hora; o
 * CloudWatch falhou EM SILÊNCIO — o comando dizia DONE e só logava WARNING —, porque cada
 * cliente montava a própria config contando com a role. Cliente novo da AWS passa por aqui.
 */
final class Credenciais
{
    /** @return array<string, mixed> mesclar na config do cliente */
    public static function config(): array
    {
        $chave = config('filesystems.disks.s3.key');
        $segredo = config('filesystems.disks.s3.secret');

        if (! $chave || ! $segredo) {
            return [];
        }

        return ['credentials' => ['key' => $chave, 'secret' => $segredo]];
    }
}
