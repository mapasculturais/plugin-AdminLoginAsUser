<?php
namespace AdminLoginAsUser;

use MapasCulturais\App;
use MapasCulturais\Exceptions\PermissionDenied;
use MapasCulturais\i;
use MapasCulturais\Plugin as MapasCulturaisPlugin;

/**
 * Permite que um administrador visualize o sistema como outro usuário.
 *
 * O modo é SOMENTE LEITURA: enquanto o administrador estiver "logado como"
 * outro usuário, nenhuma ação que altere dados é permitida (inscrever,
 * avaliar, salvar, enviar, publicar, excluir, fazer upload etc.).
 *
 * O bloqueio acontece em duas camadas:
 *  1. Rotas: requisições POST/PUT/PATCH/DELETE e ações ALL_* (que alteram
 *     dados mesmo via GET) são recusadas antes de executar.
 *  2. Entidades: qualquer save/insert/update/remove de entidade é recusado,
 *     garantindo que nada seja gravado mesmo por um caminho não previsto.
 */
class Plugin extends MapasCulturaisPlugin {

    /**
     * Rotas (controller.action) que continuam permitidas no modo somente
     * leitura. Aceita curingas no formato fnmatch, sem diferenciar maiúsculas.
     */
    const ALLOWED_ROUTES = [
        'auth.*',                                       // voltar como admin / logout
        'site.error',                                   // renderização de páginas de erro
        '*.validateEntity',                             // validação de formulário, não grava
        '*.validateProperties',                         // validação de formulário, não grava
        'registrationFieldConfiguration.validateConfig',// validação, não grava
        'panel.setUrlCookie',                           // só define um cookie de navegação
        'reports.csvDynamicGraphic',                    // download de CSV de relatório
    ];

    /**
     * Entidades internas do sistema (caches e filas) que podem ser gravadas
     * como efeito colateral de uma simples visualização.
     */
    const ALLOWED_ENTITIES_REGEX = '#(PermissionCache|PermissionCachePending|Job|DbUpdate)$#';

    /** Indica que o usuário da requisição atual foi substituído pelo usuário visualizado */
    protected static bool $impersonating = false;

    function _init()
    {
        $app = App::i();
        $plugin = $this;

        // adiciona o menu "Voltar como administrador"
        $app->hook('panel.nav', function (&$group) use ($app) {
            if (isset($_SESSION['auth.asUserId'])) {
                foreach($group['user']['items'] as $key => $item) {
                    if($item['route'] == 'auth/logout') {
                        $group['user']['items'][$key] = [
                            'route' => 'auth/asUserId',
                            'icon' => 'logout',
                            'label' => i::__('Voltar como administrador')
                        ];
                        break;
                    }
                }
            }
        });

        // adiciona o botão "logar" na listagem da gestão de usuários
        $app->hook('component(panel--card-user).actions-right:begin', function () {
            $this->part('admin-login-as-user--link');
        });

        // adiciona o botão "logar" na listagem de agentes
        $app->hook('template(agent.single.entity-actions--primary):end', function () {
                $this->part('admin-login-as-user--link');
        });

        // adiciona o botão "logar" no agente principal da aba Agentes (gestão de usuários)
        $app->hook('component(user-management--ownership-tabs).entity-actions-left:end', function () {
            $this->part('admin-login-as-user--ownership-agent');
        });

        // substitui o $app->user pelo o usuário selecionado
        $app->hook('App.get(user)', function(&$current_user) use($app) {
            if($current_user->is('admin') && isset($_SESSION['auth.asUserId'])) {
                $app = App::i();

                $user = $app->repo('User')->find($_SESSION['auth.asUserId']);

                if (!$user) {
                    return;
                }

                if (!$current_user->is('saasSuperAdmin') && $user->is('saasSuperAdmin') ||
                    !$current_user->is('saasAdmin') && $user->is('saasAdmin') ||
                    !$current_user->is('superAdmin') && $user->is('superAdmin')) {
                        throw new PermissionDenied($current_user, $user, i::__('trocar usuário'));
                }

                self::$impersonating = true;
                $current_user = $user;
            }
        });

        /* ---------------------------------------------------------------
         * MODO SOMENTE LEITURA — camada 1: rotas
         * ------------------------------------------------------------- */
        $app->hook('ALL(<<*>>):before', function () use ($app, $plugin) {
            /** @var \MapasCulturais\Controller $this */
            if (!$plugin->isImpersonating()) {
                return;
            }

            $route = "{$this->id}.{$this->action}";
            if ($plugin->isRouteAllowed($route)) {
                return;
            }

            $method = strtoupper($this->method ?? $app->request->getMethod());

            // O front-end renova periodicamente o lock de edição. No modo
            // somente leitura não renovamos e liberamos o lock criado pela
            // visualização, para não bloquear a edição do usuário real.
            if ($this->action === 'renewLock') {
                try {
                    $entity = $this->requestedEntity;
                    $token = $this->data['token'] ?? null;
                    if ($entity && $token && ($lock = $entity->isLocked()) && ($lock['token'] ?? null) === $token) {
                        $entity->unlock();
                    }
                } catch (\Throwable $e) {
                    // ignora: apenas evita manter o lock
                }
                $this->json(true);
            }

            $is_write_method = !in_array($method, ['GET', 'HEAD', 'OPTIONS']);

            // ações ALL_* executam via GET também e alteram dados
            // (publish, archive, destroy, approve, sendEvaluations...)
            $is_all_action = !method_exists($this, "{$method}_{$this->action}")
                && method_exists($this, "ALL_{$this->action}");

            if ($is_write_method || $is_all_action) {
                $plugin->deny($this);
            }
        });

        /* ---------------------------------------------------------------
         * MODO SOMENTE LEITURA — camada 2: entidades
         * ------------------------------------------------------------- */
        $entity_guard = function () use ($app, $plugin) {
            /** @var \MapasCulturais\Entity $this */
            if (!$plugin->isImpersonating()) {
                return;
            }

            if (preg_match(self::ALLOWED_ENTITIES_REGEX, get_class($this))) {
                return;
            }

            $app->log->warning(sprintf(
                '[AdminLoginAsUser] gravação bloqueada no modo somente leitura: %s (usuário visualizado #%s)',
                get_class($this),
                $_SESSION['auth.asUserId'] ?? '?'
            ));

            throw new PermissionDenied($app->user, $this, 'modify', $plugin->getDenyMessage());
        };

        foreach (['save:before', 'insert:before', 'update:before', 'remove:before'] as $event) {
            $app->hook("entity(<<*>>).{$event}", $entity_guard);
        }

        $app->hook('view.render(<<*>>):before', function () use($app) {
            /** @var \MapasCulturais\Themes\BaseV2\Theme $this */
                $this->enqueueStyle('app-v2', 'admin-login-as-user', 'css/admin-login-as-user.css');
        });

        $app->hook('template(<<*>>.main-header):after', function () {
            /** @var \MapasCulturais\Themes\BaseV2\Theme $this */
            if(isset($_SESSION['auth.asUserId'])) {
                $this->part('admin-login-as-user--select');
            }
        });

        // rota que define o usuário selecionado
        $app->hook('GET(auth.asUserId)', function () {
            /** @var Auth $this */
            $app = App::i();
            $finish = function ($as_user_id, $as_agent_id = null) use($app) {
                if ($app->request->isAjax()) {
                    $this->json(true);
                } else {
                    if($as_user_id) {
                        if($as_agent_id){
                            $app->redirect($app->createUrl('agent', 'single', [$as_agent_id]));
                        }
                        $app->redirect($app->createUrl('panel', 'index'));
                    } else {
                        $app->redirect($app->createUrl('panel', 'user-management'));
                    }
                }
            };

            $this->requireAuthentication();
            unset($_SESSION['auth.asUserId']);
            self::$impersonating = false;

            $current_user = $app->user;
            if (!$current_user->is('admin')) {
                $this->errorJson(i::__('Permissão negada'), 403);
            }

            $as_user_id = $this->data['id'] ?? false;
            $as_agent_id = $this->data['agent_id'] ?? null;

            // se não foi enviado user_id, volta como administrador
            if (!$as_user_id) {
                $finish($as_user_id);
            }

            $user = $app->repo('User')->find($as_user_id);

            // se não foi achou o usuário do user_id, volta como administrador
            if(!$user) {
                $finish($as_user_id);
            }

            if (!$current_user->is('saasSuperAdmin') && $user->is('saasSuperAdmin') ||
                !$current_user->is('saasAdmin') && $user->is('saasAdmin') ||
                !$current_user->is('superAdmin') && $user->is('superAdmin')) {
                    $this->errorJson(i::__('Permissão negada: Você não pode assumir um perfil com permissão superior a sua'), 403);
            }

            $_SESSION['auth.asUserId'] = $as_user_id;

            $finish($as_user_id, $as_agent_id);
        });

        $app->hook('auth.logout:after', function () {
            if (isset($_SESSION['auth.asUserId'])) {
                unset($_SESSION['auth.asUserId']);
            }
        });
    }

    /**
     * Retorna true se a requisição atual está no modo "ver como usuário".
     */
    function isImpersonating(): bool
    {
        if (!isset($_SESSION['auth.asUserId'])) {
            return false;
        }

        // acessar $app->user dispara o hook App.get(user), que marca a troca
        $user = App::i()->user;

        return self::$impersonating && !$user->is('guest') && $user->id == $_SESSION['auth.asUserId'];
    }

    function isRouteAllowed(string $route): bool
    {
        foreach (self::ALLOWED_ROUTES as $pattern) {
            if (fnmatch($pattern, $route, FNM_CASEFOLD)) {
                return true;
            }
        }
        return false;
    }

    function getDenyMessage(): string
    {
        return i::__('Modo somente visualização: enquanto estiver acessando como outro usuário não é possível realizar ações (inscrever, avaliar, salvar, enviar, excluir etc.). Clique em "Voltar como administrador" para sair deste modo.');
    }

    /**
     * Recusa a requisição atual: JSON para chamadas da API/AJAX, página 403 nas demais.
     */
    function deny(\MapasCulturais\Controller $controller): void
    {
        $app = App::i();
        $message = $this->getDenyMessage();

        $app->log->warning(sprintf(
            '[AdminLoginAsUser] ação bloqueada no modo somente leitura: %s %s.%s (usuário visualizado #%s)',
            $controller->method,
            $controller->id,
            $controller->action,
            $_SESSION['auth.asUserId'] ?? '?'
        ));

        if ($app->request->isAjax() || strtoupper($controller->method) !== 'GET') {
            $controller->errorJson($message, 403);
        }

        throw new PermissionDenied($app->user, null, $controller->action, $message);
    }

    function register() {}
}
