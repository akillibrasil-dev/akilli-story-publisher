# Akilli Story Publisher v0.1.1

Plugin WordPress independente para distribuição de imagens JPEG 1080 × 1920 nos Stories do Instagram Business e de páginas do Facebook. Não gera imagens, CTAs ou notícias, não insere mídia no artigo e não publica no feed.

**Estado:** MVP para homologação, não produção validada. O App Meta foi configurado segundo o relatório recebido; nenhuma chamada autenticada de publicação foi executada durante o desenvolvimento do plugin.

## Instalação

1. WordPress 6.5+, PHP 8.2+, extensão Sodium, HTTPS, MySQL/MariaDB, uploads graváveis e acessíveis externamente. A ativação cria a tabela `{$prefix}aksp_jobs` e registra o cron `aksp_tick`.
2. Instale o ZIP (Plugins > Adicionar plugin > Enviar plugin) e ative. Menu **Akilli Stories**.
3. Os IDs iniciais são preenchidos com os dados informados: App `1506539578092805`, Config `1144404168487287`, Página `897754133579178`, Instagram `17841406776595764`, Graph `v27.0`. Todos são editáveis. Nenhuma credencial secreta está no código.
4. Configure o App Secret preferencialmente em `wp-config.php`, antes da linha de encerramento da configuração: `define('AKSP_META_APP_SECRET', 'SEU_SEGREDO');` (ou informe no campo de senha do painel; ele será cifrado com Sodium e chave derivada dos salts do WordPress). Nunca cole em GitHub, mensagens ou logs. Mudanças dos salts invalidam os tokens cifrados. Configure a modalidade de token de usuário no Facebook Login for Business; o fluxo tenta trocar o token inicial por token de longa duração e obter token da Página. Se o Config ID usar token de usuário do sistema, a configuração precisa ser ajustada ou o fluxo adaptado.
5. Confirme a URL de callback exibida no painel. Para Akilli News: `https://akillibrasil.com/news/wp-json/akilli-story/v1/oauth/callback`. Ela deve coincidir exatamente com a autorizada na Meta. Use permalinks REST ativos e HTTPS; o navegador deve permanecer logado no WordPress durante o OAuth.
6. Clique **Autorizar / reconectar Meta**, autorize a Página e o Instagram associados. A API verifica o vínculo e `can_post`. Confirme separadamente que @akillinews.brasil é Business (não apenas Creator), e que as permissões `instagram_basic`, `instagram_content_publish`, `pages_show_list`, `pages_read_engagement`, `pages_manage_posts` foram concedidas aos ativos. A conexão de leitura não prova publicação. Tokens revogados ou expirados exigem nova autorização; não prometemos renovação automática.
7. Com a automação REST desligada, use **Publicação manual de teste**: selecione o ID de um artigo publicado, envie JPEG de 1080 × 1920 (até 8 MiB), escolha as redes e confirme a publicação pública. O teste usa a mesma fila e idempotência; não cria attachment. Consulte o histórico. Somente após validar as duas redes, habilite a automação REST. A atualização v0.1.1 migra a tabela com a coluna `manual` (tarefas antigas permanecem REST) e preserva configurações e tokens. Tarefas manuais continuam processáveis com a automação REST desativada. Uma tarefa REST já existente para o mesmo destino não é convertida nem duplicada.

## Cron

A fila SQL é a fonte de verdade. Usa Action Scheduler quando já disponível no site, com fallback WP-Cron de 60 segundos. Não instala dependência de terceiros. Em produção, configure cron real do servidor a cada minuto, usando WP-CLI no diretório do WordPress (substitua o caminho):

```sh
* * * * * cd /CAMINHO/WORDPRESS && wp cron event run --due-now --quiet
```

Se usar `DISABLE_WP_CRON`, confirme antes que o cron externo está operacional. Não use tarefas sobrepostas prolongadas. Cada job tem lock atômico no banco. A ação final tem estado persistido antes de envio: se a rede cair durante a publicação, o estado `uncertain` impede repetição automática. Revise manualmente a rede e o ID de mídia; não apague a linha para contornar a idempotência. O reprocessamento no painel vale apenas para falhas definitivas. A reconciliação de estados incertos ainda é manual.

## Contrato REST (PublicaBot)

Somente usuários com `publish_posts` e capacidade de editar o post podem enviar jobs ou consultar seu status. Recomenda-se usuário dedicado com Application Password e HTTPS. A senha de aplicação é do WordPress, não da Meta.

```sh
curl -u "$WP_USER:$WP_APP_PASSWORD" \
  -H 'Content-Type: application/json' \
  -X POST 'https://akillibrasil.com/news/wp-json/akilli-story/v1/publish' \
  -d '{"post_id":1258,"story_image_url":"https://akillibrasil.com/stories/1258.jpg","platforms":["instagram","facebook"],"publish_now":true}'
```

- `post_id`: artigo WordPress efetivamente publicado.
- `story_image_url`: URL HTTPS pública, JPEG 1080 × 1920, até 8 MiB. O domínio do site é aceito; outros precisam ser permitidos explicitamente no painel. Redirecionamentos são recusados; a HTTP API segura verifica destinos. O plugin cria uma cópia com nome aleatório em `uploads/akilli-stories`, sem criar attachment. O diretório precisa impedir listagem de arquivos e execução de scripts; não colocar conteúdo confidencial nele. A Meta precisa conseguir acessar a cópia por HTTPS. A limpeza periódica remove arquivos próprios antigos que não são necessários para jobs recentes. A imagem pode ficar acessível diretamente até a limpeza (normalmente após 48h se não houver falhas ou fila). Os arquivos de jobs pendentes/falhos podem ser mantidos até nove dias; depois disso, será preciso intervenção técnica se a imagem expirou. Não há alteração no post, RSS, metadados sociais ou mídia destacada.
- `platforms`: array com `instagram` e/ou `facebook`.
- `publish_now`: booleano; se `false`, envie `scheduled_at` em ISO 8601 com fuso (até sete dias). A API retorna HTTP 202 com `jobs` e IDs, não a confirmação de publicação. Duplicatas retornam HTTP 200 com a tarefa existente. Caso uma rede não consiga entrar na fila, retorna 503 com as redes afetadas; repetir o payload não duplica as demais.
- Consulte `GET /wp-json/akilli-story/v1/jobs/{id}` com a mesma autenticação. Estados: `queued`, `running`, `published`, `failed`, `uncertain`. `published` representa a confirmação da API. Um ID de publicação pode estar ausente se a Meta retornar somente `success=true`.

Idempotência: restrição única por post, plataforma e conta de destino. Não há republicação deliberada de Story já publicado nesta versão. A tela permite reenfileirar erros definitivos sem duplicar a outra plataforma. Se o artigo for despublicado antes da execução, a tarefa falha.

## Fluxos Meta

- Instagram: POST `/{ig-id}/media` (`image_url`, `media_type=STORIES`), GET `/{container-id}?fields=status_code`, POST `/{ig-id}/media_publish` (`creation_id`).
- Facebook: POST `/{page-id}/photos` (`url`, `published=false`), POST `/{page-id}/photo_stories` (`photo_id`). Nenhuma operação `feed` é utilizada.
- API usa Bearer token e `appsecret_proof`; erros registram HTTP, código/subcódigo e trace, sem tokens nem resposta bruta. As requisições de troca OAuth seguem o endpoint oficial, que recebe parâmetros sensíveis: desabilite logs HTTP verbosos em produção.
- Documentação: https://www.postman.com/meta/instagram/documentation/6yqw8pt/instagram-api ; https://developers.facebook.com/docs/graph-api/reference/page/photos/ ; https://developers.facebook.com/docs/graph-api/guides/error-handling/

## Validação e limitações

`php tests/smoke.php` executa testes locais com mocks, sem credenciais e sem chamadas reais. `find . -name '*.php' -print0 | xargs -0 -n1 php -l` verifica sintaxe. Há um workflow CI no pacote de código-fonte. Ainda é necessário validar a instalação em WordPress de staging, o banco, o callback OAuth real, o cron, o acesso da Meta à imagem, as permissões efetivas, o fluxo de publicação de cada rede e a prevenção de duplicatas em concorrência real. Não se trata de uma auditoria de segurança completa. O plugin não tem UI de edição de imagem no editor nesta versão, nem App Review, central de licenciamento ou integração do PublicaBot implementada. Desconectar no painel remove o token local e pausa a fila; revogação da autorização deve ser realizada na Meta. Desativar o plugin não apaga os dados. Revise política de privacidade, termos e exclusão de dados antes da distribuição externa.

## GitHub

Repositório proposto `akillibrasil-dev/akilli-story-publisher` (privado inicialmente). O pacote de código-fonte é organizado para commit inicial, incluindo testes e CI. O ZIP instalável não inclui arquivos de CI nem testes. Após criar o repositório vazio na conta correta, importe estes arquivos, sem adicionar segredos.
