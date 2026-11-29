# wp_upload_media — Bridge 2.9.0

Recebe base64 (ou data URI), valida pelos primeiros bytes, recusa SVG, converte
PNG/JPEG para WebP e devolve `id` e `url`.

MCP: `wp_upload_media {nome, dados, titulo?, alt?, legenda?, descricao?, parent?, webp?, qualidade?, sem_perda?}`
REST: `POST /sv-bridge/v1/media` com `action: "upload"`.

Qualidade: sem `qualidade` → PNG sem perda, JPEG 82. PNG com `qualidade` abaixo de 90
é elevado a 90. Falha na conversão: grava o original e devolve `converted:false` + `motivo`.
