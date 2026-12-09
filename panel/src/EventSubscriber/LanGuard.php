<?php

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Panel ouvert au réseau local : depuis l'hôte lui-même, accès libre ; depuis une autre machine,
 * mot de passe (HTTP Basic, utilisateur « paul », hash dans PANEL_PASSWORD_HASH, voir scripts/panel-password)
 * et jamais l'API (réservée à l'exécuteur, via la passerelle de l'hôte).
 * ponytail: Basic sur HTTP en clair, lisible par qui écoute le réseau local ; HTTPS (proxy) si le réseau n'est pas de confiance.
 */
#[AsEventListener(KernelEvents::REQUEST, priority: 512)]
final class LanGuard
{
    public function __construct(#[Autowire('%env(default::PANEL_PASSWORD_HASH)%')] private ?string $hash)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || \in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)) {
            return;
        }
        if (str_starts_with($request->getPathInfo(), '/api')) {
            $event->setResponse(new Response('API réservée à l\'hôte.', 403));
        } elseif (!$this->hash) {
            $event->setResponse(new Response("Accès réseau désactivé : définir d'abord un mot de passe sur le Mac (scripts/panel-password).", 403));
        } elseif ('paul' !== $request->getUser() || !password_verify((string) $request->getPassword(), $this->hash)) {
            $event->setResponse(new Response('Mot de passe requis.', 401, ['WWW-Authenticate' => 'Basic realm="Labo agent", charset="UTF-8"']));
        }
    }
}
