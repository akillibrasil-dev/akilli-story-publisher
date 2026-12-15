=== Akilli Story Publisher ===
Contributors: akillibrasil
Tags: instagram, facebook, stories, automation
Requires at least: 6.5
Requires PHP: 8.2
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Plugin para publicar imagens editoriais em Stories através da Meta Graph API.

== Description ==
Recebe imagens por REST, valida o formato JPEG 1080 x 1920 e enfileira publicações independentes por rede. Não modifica o conteúdo do artigo. Necessita de Meta App configurado, autorização das contas, HTTPS e cron. Nenhum serviço de geração de imagens é utilizado. Imagens e metadados técnicos são enviados à Meta para publicação. Consulte README.md antes da ativação em produção.

== Installation ==
Instale o ZIP, ative, acesse Akilli Stories e siga README.md. Publicação desativada por padrão.

== Changelog ==
= 0.1.1 =
Publicação manual de teste no painel, upload JPEG independente, identificação de origem e migração de fila sem alterar credenciais. A automação REST permanece desativada por padrão.
= 0.1.0 =
MVP de homologação: OAuth, endpoint REST, filas, validação de imagem, histórico, idempotência e reprocessamento de falhas definitivas.
