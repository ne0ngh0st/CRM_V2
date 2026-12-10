<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        then: function () {
            // Entrada de sistemas externos. Fica FORA do grupo `web` (sem
            // sessão, sem CSRF) mas dentro de routes/, que é onde se procura
            // rota. TrustProxies continua global, então $request->ip() ainda
            // lê o X-Forwarded-For do ALB — o throttle depende disso.
            Route::group([], base_path('routes/webhooks.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(append: [
            // Perfil "Cadastro" só alcança /cadastros. Antes do Inertia, para o redirect
            // não pagar as props compartilhadas.
            \App\Http\Middleware\RestringirPerfilCadastro::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            // Presença ("N online agora" da Equipe). Só age em terminate(), depois de a
            // resposta sair — ver App\Http\Middleware\RegistrarAtividade.
            \App\Http\Middleware\RegistrarAtividade::class,
        ]);

        /*
         * Atrás do Application Load Balancer da AWS, é o ALB que termina o TLS e fala
         * HTTP com as instâncias. Sem confiar nos headers X-Forwarded-*:
         *
         * - url()/route() geram "http://" → mixed content, e o Inertia quebra ao seguir
         *   um redirect que muda de esquema;
         * - $request->ip() devolve o IP do próprio ALB, o que envenena a auditoria de
         *   `simulacoes_usuario` (que grava o IP de quem simulou) e qualquer rate limit.
         *
         * ⚠️ `at: '*'` confia em QUALQUER proxy, o que só é seguro porque as instâncias
         * não são alcançáveis diretamente: o security group aceita a porta 80 apenas do
         * security group do ALB. Se um dia a instância ganhar acesso público direto,
         * trocar '*' pelos CIDRs das subnets do balanceador.
         *
         * ⚠️ Servidor único (sem ALB, docs/reducao-custos-aws.md): a instância É pública,
         * e o '*' continua seguro só porque o nginx SOBRESCREVE os X-Forwarded-* com os
         * valores reais da conexão (bloco do modo `unico` em infra/provisionar-servidor.sh).
         * Quem tirar aquilo de lá precisa trocar este '*' no mesmo commit.
         */
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
