# Plugin Admin Login as User

Plugin que permite a um administrador **visualizar** o sistema como outro usuário,
pelo botão **logar** na gestão de usuários e na página do agente. É útil para dar
suporte, porque o administrador vê exatamente o que o usuário vê.

O acesso é **somente visualização**: nesse modo não é possível inscrever, avaliar,
salvar, enviar, publicar, excluir nem realizar qualquer outra ação em nome do usuário.

## Requisitos

- Mapas Culturais v7 com o tema BaseV2 (testado na versão 7.9).
- Um usuário com papel `admin` (ou superior) para usar o recurso.

## 1. Baixar o plugin

Clone o repositório dentro da pasta de plugins da sua instalação, **com o nome
de pasta `AdminLoginAsUser`** (o nome precisa ser igual ao namespace do plugin):

```bash
cd /caminho/da/instalacao/plugins
git clone https://github.com/mapasculturais/plugin-AdminLoginAsUser.git AdminLoginAsUser
```

Em instalações baseadas no repositório `mapasculturais-base-project`, a pasta é
`plugins/` na raiz do projeto.

## 2. Habilitar o plugin

Adicione o plugin à chave `plugins` de um arquivo de configuração, por exemplo
`docker/common/config.d/plugins.php`:

```php
<?php

return [
    'plugins' => [
        // ... outros plugins
        'AdminLoginAsUser' => ['namespace' => 'AdminLoginAsUser'],
    ]
];
```

## 3. Aplicar

**Instalação com Docker** (o `Dockerfile` copia `plugins/` para dentro da imagem):
é preciso reconstruir a imagem e recriar o contêiner. Copiar os arquivos para um
contêiner em execução não é suficiente, porque a alteração se perde quando o
contêiner é recriado.

```bash
docker compose build mapasculturais
docker compose up -d mapasculturais
```

**Instalação sem Docker:** reinicie o PHP-FPM / servidor web e limpe o cache da
aplicação, se houver.

## 4. Conferir

1. Entre como administrador e abra **Gestão de usuários**.
2. No cartão de um usuário deve aparecer o botão **logar**. O botão também
   aparece na página do agente e na aba Agentes da gestão de usuários.
3. Ao clicar, uma faixa amarela no topo informa que você está *somente
   visualizando* o sistema como aquele usuário.
4. Para sair, clique em **Voltar como administrador** (na faixa ou no menu do
   usuário). Sair da conta (logout) também encerra o modo.

## Quem pode usar

- Qualquer usuário com papel `admin` pode usar o recurso.
- Ninguém pode assumir um perfil de nível superior ao seu: um `admin` não visualiza
  como `superAdmin`, um `superAdmin` não visualiza como `saasAdmin`, e assim por diante.

## Modo somente visualização

Enquanto o administrador estiver visualizando como outro usuário:

- **Permitido:** navegar e ver todas as páginas, painéis, inscrições, formulários
  e dados que o usuário vê, incluindo as telas de edição (para ver o que o usuário vê).
- **Bloqueado:** qualquer ação que altere dados, como:
  - inscrever-se, salvar ou enviar uma inscrição;
  - avaliar ou enviar avaliações;
  - editar, publicar, arquivar ou excluir entidades;
  - enviar arquivos;
  - aceitar ou recusar solicitações.

  O administrador recebe a mensagem *"Modo somente visualização…"* (HTTP 403).

O bloqueio funciona em duas camadas:

1. **Rotas:** as requisições `POST`, `PUT`, `PATCH` e `DELETE` são recusadas antes
   de executar. As ações `ALL_*` dos controladores também são recusadas, porque
   alteram dados mesmo quando chamadas por `GET`.
2. **Entidades:** qualquer `save`, `insert`, `update` ou `remove` de entidade é
   recusado. Assim nada é gravado, mesmo por um caminho que a camada de rotas
   não tenha previsto.

Exceções permitidas, por não alterarem dados (constantes no início de `Plugin.php`):

| Tipo | Itens |
|------|-------|
| Rotas (`ALLOWED_ROUTES`) | `auth.*`, `site.error`, `*.validateEntity`, `*.validateProperties`, `registrationFieldConfiguration.validateConfig`, `panel.setUrlCookie`, `reports.csvDynamicGraphic` |
| Entidades (`ALLOWED_ENTITIES_REGEX`) | caches de permissão (`*PermissionCache`, `PermissionCachePending`), `Job`, `DbUpdate` |

Bloqueio de edição (lock): abrir uma tela de edição como o usuário cria um lock em
nome dele. Nesse modo o plugin não renova esse lock e o libera na primeira
renovação, para não impedir o usuário real de editar.

### Auditoria

Cada tentativa bloqueada é registrada como `WARNING` no log da aplicação, com o
prefixo `[AdminLoginAsUser]`, por exemplo:

```
[AdminLoginAsUser] ação bloqueada no modo somente leitura: POST registration.send (usuário visualizado #6)
```

Em instalações Docker, o log fica em `docker-data/logs/app.log`.

## Desinstalar

1. Remova a linha `'AdminLoginAsUser' => [...]` da configuração de plugins.
2. Apague a pasta `plugins/AdminLoginAsUser`.
3. Reconstrua a imagem e recrie o contêiner (Docker) ou reinicie o PHP.
