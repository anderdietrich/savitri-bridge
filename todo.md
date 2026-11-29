# 2.9.0 — wp_upload_media (tarefa da Kelly / Anderson)

- [x] Conferir que o workspace = servidor 2.8.0 + só o upload novo (diff limpo)
- [ ] Endurecer enviar(): function_exists + require guardado + try/catch (nunca fatal)
- [ ] try/catch no dispatcher MCP e no REST para a ação upload
- [ ] Versão 2.9.0 (main + readme)
- [ ] Deploy seguro: script one-shot com token, backup .bak, sha1 conferido, apagar depois
- [ ] Teste real: PNG descartável → ID, URL 200, alt gravado, apagar anexo
- [ ] Apagar post 425 _teste-kelly-apagar
- [ ] Zip 2.9.0 em artifacts + assinatura da tool para a Kelly
