# ClickTrail

[![WordPress tested](https://img.shields.io/badge/WordPress-v7.2%20tested-3858e9.svg)](https://wordpress.org)

![ClickTrail](.github/clicktrail-cover.png)

**Mantenha a campanha ligada à conversão.**

Alguém clica no seu anúncio. Três páginas depois, envia um formulário ou faz um pedido. A essa altura as UTMs já saíram da URL, e o lead parece ter vindo do nada.

O ClickTrail guarda aquilo com que o visitante chegou: as UTMs, o ID de clique do anúncio e o referenciador, da primeira visita e da mais recente. Quando ele converte, o ClickTrail salva esse contexto no envio do formulário ou no pedido do WooCommerce. Para um agendamento do Calendly, registra a campanha mais recente e o ID de clique que o link de agendamento levou. Você abre o registro e vê de onde ele veio.

O ClickTrail registra o que chegou. Ele não decide qual clique merece o crédito pela venda.

## O que você vê

- **No envio do formulário e no e-mail de notificação.** Os campos `ct_*` que você adicionar são preenchidos no envio: origem, mídia, campanha, ID de clique, página de entrada. Coloque `ct_source_summary` no e-mail e ele mostra algo como `Google Ads / spring-sale / /landing`.
- **No pedido do WooCommerce.** Uma caixa Marketing Attribution no pedido e uma coluna Source na lista de pedidos. A campanha é salva antes de o comprador sair para uma página de pagamento externa.
- **Em uma tela.** `ClickTrail > Conversions` lista os envios de formulário, pedidos, cadastros e eventos de webhooks assinados que o ClickTrail registrou no seu servidor, com origem, mídia, campanha e página de entrada do primeiro e do último toque. Filtre, pesquise e exporte em CSV. Grátis, no seu próprio site, sem conta. Ainda não lançado: está na `main` e entra na próxima versão.
- **No Google Tag Manager, se você usa.** Os eventos do navegador chegam ao `dataLayer` com a campanha junto. A entrega server-side opcional envia eventos em JSON para um endpoint que você escolher.

## Por onde começar

Escolha o caminho que combina com o seu site.

- **Loja WooCommerce**: ative Capture e WooCommerce. Os pedidos passam a levar a campanha. Ative os eventos de vitrine depois, se quiser sinais de funil.
- **Formulários de leads**: ative Capture e Forms e adicione os campos `ct_*` que quer guardar. Settings > Forms > Form field setup adiciona um conjunto padrão a um formulário do Gravity Forms, WPForms Pro, Formidable Forms ou Forminator com um clique. O Fluent Forms e o Ninja Forms guardam a atribuição com cada envio mesmo sem campos. [Campos de formulário](#campos-de-formulário) cobre cada plugin de formulário.
- **GTM ou GTM server-side**: ative Capture, Events e Delivery. Os eventos vão para o `dataLayer`, e o ClickTrail pode enviar JSON para um endpoint que você definir.

Depois, faça o teste de [Como validar que está funcionando](#como-validar-que-está-funcionando): uma visita com um link de teste, um formulário ou pedido de teste e uma olhada no que ficou salvo. O [guia de casos de uso](docs/guides/USE-CASES.md) e os [tutoriais](docs/tutorials/README.md) mostram cada caminho.

## O que ele faz

O ClickTrail só age nas partes que você ativa e configura. É isso que "configurado" significa em toda esta documentação.

- **Captura**: primeiro e último toque, cada um com UTMs, ID de clique do anúncio e referenciador. Visitas sem UTMs são classificadas pelo referenciador: busca, social, assistentes de IA como o ChatGPT, ou referência. Quando um visitante volta por um novo anúncio, é o clique mais recente que segue adiante. O ClickTrail guarda isso em um cookie first-party com uma cópia no `localStorage` (`sessionStorage` quando os dois estão bloqueados) e deixa de fora as visitas que você faz logado como administrador. O escopo do cookie (aba Capture) pode compartilhar os cookies entre `www`, o domínio sem `www` e outros subdomínios do site; instalações existentes mantêm cookies só do host até você mudar isso. No Safari, que encurta os cookies gravados por scripts, um cookie que sumiu é restaurado a partir da cópia guardada no navegador enquanto ela ainda vale e, com **Re-issue the attribution cookie from the server** ligado (instalações novas; as existentes ativam manualmente), o servidor grava o mesmo cookie de novo após o consentimento. Ainda não testado no próprio Safari.
- **WooCommerce**: salva a campanha no pedido antes do redirecionamento para um pagamento externo, no checkout clássico e em blocos, e a volta do PayPal ou do Stripe não a sobrescreve. Opcional: um evento `purchase` com a campanha na página de agradecimento (um rastreador ou gerador de prévia de link que abra essa página não o consome), eventos de vitrine (`view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart`, `begin_checkout`) e eventos de status do pedido. Em instalações novas, uma compra conta quando o pedido é pago, não quando a página de agradecimento abre; a página de agradecimento vira uma etapa do funil (`ct_thank_you_view`). Sites existentes mantêm o comportamento antigo até mudarem Events > Purchase counts when (testado com testes unitários, ainda não com um gateway de pagamento real). Pedidos que alguns fluxos de pagamento expresso ou de botões inteligentes criam fora do checkout normal ficam sem dados do ClickTrail. Os dados do pedido têm exportação, exclusão, retenção e tratamento na desinstalação.
- **Easy Digital Downloads (3.0+)**: salva a campanha no pedido quando ele é criado, antes de qualquer pagamento externo como Stripe ou PayPal, e envia um único evento `purchase` a partir do recibo, com `event_id` `purchase_edd_<ID do pedido>`. Recarregar o recibo não o envia de novo. Nada é guardado nem enviado sem o consentimento que as suas configurações exigem. Os dados do pedido têm exportação, exclusão, retenção e tratamento na desinstalação.
- **Ultimate Member**: um cadastro por um formulário do Ultimate Member guarda a atribuição do visitante no novo usuário (metadados de usuário `_clicutcl_*`, só com consentimento de marketing) e envia um evento `sign_up`. Usuários criados no wp-admin não recebem nada. Os metadados têm exportação, exclusão, retenção e tratamento na desinstalação.
- **Formulários**: no envio, o ClickTrail preenche os campos `ct_*` que você adicionou a partir do cookie do próprio visitante, então o envio e o e-mail recebem os mesmos valores. O Contact Form 7 preenche as tags que você referenciar. O Fluent Forms guarda a atribuição com cada envio sozinho; adicione campos Hidden com Name Attribute `ct_<chave>` para vê-la na entrada e na exportação CSV. O Ninja Forms também a guarda com o envio, e um envio do Elementor Forms (Pro) sem campo `ct_*` ainda fica no registro do próprio ClickTrail. O Gravity Forms também ganha um rótulo de canal, nove merge tags `{clicutcl_*}` e uma chave por formulário. `ct_source_summary` guarda `canal / campanha / caminho da página de entrada` e `ct_channel` só o canal. O servidor gera esses campos vazios para que um cache de página nunca entregue a atribuição de um visitante a outro (o filtro `clicutcl_render_server_attribution_values` reativa os valores em sites sem cache); o navegador preenche depois do carregamento os campos que encontra, o cookie enviado junto com o formulário os corrige, e chaves que o cookie não tem ficam vazias em vez de mantidas. Páginas de formulário não precisam de exclusão do cache.
- **WhatsApp**: um clique em um link `wa.me`, `api.whatsapp.com` ou `whatsapp://` envia um evento `contact_whatsapp_start` (com consentimento). Com **Acrescentar atribuição à mensagem** (Append attribution to message) ativado (desativado por padrão), a mensagem termina com um código curto `Ref: CT-XXXXXXXX` em vez da atribuição em si; um administrador cola o código em Diagnostics para ver o primeiro e o último toque e o ID de clique desse visitante.
- **Agendamentos e seus outros domínios**: links para domínios que você aprova levam a campanha, com um token assinado entre os seus próprios sites. Os links do Calendly levam o clique mais recente e a decisão de consentimento do visitante, e o webhook assinado do Calendly registra o agendamento como `book_appointment` com as UTMs. Iframes de agendamento ou de formulário que o seu próprio script carrega também podem levar a campanha, via `window.ClickTrail.decorateEmbedUrl()`, para os hosts que você listar.
- **Eventos e entrega**: eventos do navegador para o `dataLayer`, uma entrada REST, webhooks assinados de Calendly, HubSpot e Typeform, atualizações de ciclo de vida e eventos únicos do WordPress como `login`, `sign_up` e `comment_submit`. A entrega server-side opcional adiciona fila de novas tentativas e diagnósticos.

## Consentimento e privacidade

Quando as suas configurações exigem consentimento, o ClickTrail não guarda nada até o visitante aceitar. Ele pode seguir o próprio banner, Cookiebot, OneTrust, Complianz, CookieYes, a WP Consent API, o Google Tag Manager ou uma fonte personalizada, ou detectar a fonte para você. Ele acompanha mudanças que o visitante fizer depois no Cookiebot, no Complianz e no CookieYes. Com a WP Consent API, ele lista seus cookies sob o serviço ClickTrail e segue uma decisão tomada para esse serviço. Quando o consentimento é retirado, o ClickTrail limpa o que guardou e remove dos links os parâmetros que ele mesmo adicionou. Itens na fila de entrega verificam o consentimento de novo logo antes do envio, e a decisão fica sincronizada entre abas. O consentimento pode ser strict, relaxed ou por região do visitante. O modo por região precisa de um filtro de desenvolvedor que informe o país do visitante (ou que confie no cabeçalho de país do seu CDN); sem isso, o ClickTrail pede consentimento em todo lugar.

Páginas de entrada e referenciadores guardados perdem parâmetros como e-mail, telefone, token e senha. Eventos de envio de formulário guardam hashes SHA-256 do e-mail e do telefone, não os valores em si. O ClickTrail apaga os dados de campanha que guarda, inclusive a campanha salva em pedidos e em cadastros de usuários, quando ficam mais antigos que o período de retenção que você escolher (90 dias por padrão). A exclusão roda uma vez por dia, em lotes, então num site movimentado ela pode atrasar. Os valores salvos nas entradas de formulário ficam com o seu plugin de formulário. O ClickTrail não precisa de conta e não envia nada para a Vizuh: os dados só saem do seu site pelo que você configurar, como a entrega server-side ou as tags que você roda no Google Tag Manager.

O ClickTrail ajuda você a implementar o consentimento. A conformidade do seu site continua dependendo das suas exigências legais e das suas configurações.

## O que ele não faz

- Não prova qual clique causou uma venda e não decide qual canal merece a receita.
- Não acompanha uma mesma pessoa entre dispositivos.
- Não captura atribuição de visitantes com JavaScript desativado ou bloqueado. Só o script do navegador cria o cookie de atribuição (com o Re-issue ligado, o servidor grava de novo o mesmo valor), e nenhum código PHP lê UTMs ou IDs de clique da URL. Por isso, um lead desse visitante fica sem atribuição, a menos que uma visita anterior tenha deixado o cookie. Isso mantém seguras as páginas de formulário em cache (#152). O filtro opcional `clicutcl_render_server_attribution_values` apenas escreve nos formulários os valores de um cookie que já existe, em sites sem cache de página; ele não captura nada da URL.
- Não é uma plataforma de analytics ou de relatórios. A tela Conversions é uma lista de conversões registradas, sem gráficos, totais ou relatórios por canal. Também não é uma plataforma hospedada de GTM server-side, um gestor de leads nem um otimizador de anúncios. Ele trabalha ao lado do GA4 e do GTM; para call tracking, lead scoring ou otimização de investimento em anúncios, combine-o com uma ferramenta especializada.
- Não instala pixels de anúncios. Meta Pixel, Google tag, TikTok Pixel, LinkedIn Insight Tag, Pinterest Tag e Reddit Pixel continuam com você, normalmente no GTM.
- Não envia eventos diretamente para Meta, Google, LinkedIn, Pinterest, TikTok ou Reddit. A entrega server-side envia o JSON do próprio ClickTrail para a URL de coletor que você definir. As opções de entrega com nome de Meta, Google Ads / GA4, LinkedIn, Pinterest e TikTok enviam os mesmos campos do evento com `schema_version` 2 e um rótulo `collector`, para um coletor ou contêiner de GTM server-side que você configura para repassá-los.

## O que já testamos

Estes rodaram de ponta a ponta em um site WordPress de teste descartável, com um navegador real (o harness `tools/qa/e2e`): Contact Form 7, Fluent Forms, WPForms Lite, Formidable Forms, Forminator, MetForm, SureForms, Easy Digital Downloads (só o gateway Store), Ultimate Member, checkout em blocos do WooCommerce com um pedido de teste em pagamento na entrega, e o webhook assinado do Calendly com um payload de teste. O Contact Form 7 e o webhook do Calendly rodam de novo na CI a cada mudança na `main`; os outros rodaram em versões anteriores.

Ainda não rodaram em um site de teste: Gravity Forms, Elementor Forms (Pro), Ninja Forms, Everest Forms, JetFormBuilder, Kadence Blocks Forms, WPForms Pro, os webhooks do HubSpot e do Typeform, um agendamento real no Calendly, a entrega server-side para um coletor real, gateways de pagamento reais (Stripe, PayPal, Square), o checkout clássico (shortcode) do WooCommerce, plataformas de consentimento além do banner do próprio ClickTrail, a configuração de campos de formulário com um clique, o campo `ct_source_summary` em uma entrada ou e-mail guardado, o Safari e plugins reais de cache ou de otimização.

Ter código para uma integração não prova que ela funciona em produção. O status atual está na [referência de integrações](docs/reference/INTEGRATIONS.md) e no [ledger legível por máquina](docs/reference/integration-capabilities.json), com os registros de execução em `tools/qa/e2e/EVIDENCE-*.md`. O [plano de fases](docs/guides/RELEASE-PHASING-AND-INTEGRATION-DOCS.md) mostra o que será verificado em seguida.

## Referência

**IDs de clique suportados**

| Plataforma | Parâmetros |
|---|---|
| Google | `gclid`, `wbraid`, `gbraid` |
| Meta | `fbclid` |
| TikTok | `ttclid` |
| Microsoft | `msclkid` |
| X / Twitter | `twclid` |
| LinkedIn | `li_fat_id` |
| Snapchat | `sccid`, `snap_cid` |
| Pinterest | `epik`, `pin_cid` |
| Reddit | `rdt_cid` |
| Mailchimp | `mc_cid`, `mc_eid` |
| Display & Video 360 | `dclid` |

Marcadores de mídia paga também são capturados como campos do toque, mas nunca viram o ID de clique selecionado: `gad_source` e `gad_campaignid` (Google Ads sem `gclid`, classificado como `Google Ads`) e `oppref` (classificado como `ChatGPT Ads`).

**Integrações**

- **Formulários**: Contact Form 7, Elementor Forms (Pro), Everest Forms, Fluent Forms, Formidable Forms, Forminator, Gravity Forms, JetFormBuilder, Kadence Blocks Forms (bloco Advanced Form), MetForm, Ninja Forms, SureForms, WPForms
- **Comércio**: WooCommerce, Easy Digital Downloads (3.0+)
- **Cadastro**: Ultimate Member
- **Webhooks**: Calendly, HubSpot, Typeform
- **Fontes de consentimento**: banner do ClickTrail, Cookiebot, OneTrust, Complianz, CookieYes, WP Consent API, GTM, personalizada
- **Chaves de adaptadores server-side**: coletor genérico, sGTM, Meta CAPI, Google Ads / GA4, LinkedIn CAPI, Pinterest Conversions API, TikTok Events API. Todas enviam o JSON do ClickTrail para a URL do seu coletor. As chaves com nome de plataforma enviam `schema_version` 2 com um rótulo `collector` (por exemplo `meta_capi`) e não chamam a plataforma.
- **Campos extras capturados**: `utm_id`, `utm_source_platform`, `utm_creative_format`, `utm_marketing_tactic`, `fbc`, `fbp`, `_ttp`, `li_gc`, `ga_client_id`, `ga_session_id`
- **Cache e minificação**: as quatro tags de script do ClickTrail (`clicutcl-consent-bridge-js`, `clicutcl-attribution-js`, `clicutcl-consent-js`, `clicutcl-events-js`) têm `nowprocket data-no-optimize="1" data-no-defer="1" data-noptimize="1" data-cfasync="false"`, e os scripts entram nos filtros de exclusão de WP Rocket, LiteSpeed Cache, Autoptimize, Perfmatters, SiteGround Speed Optimizer e da minificação do FlyingPress; o NitroPack recebe `data-nitropack-exclude="true"` quando ativo. O FlyingPress não documenta filtro de delay nem de defer: adicione `clicutcl` e `clicktrail-consent-mode` às exclusões de Delay JavaScript dele (o Site Health avisa quando o FlyingPress está ativo). Sem essas exclusões, um recurso de Delay JavaScript só roda os scripts na primeira interação, tarde demais para registrar a visita de entrada. Para conferir: veja o código-fonte da página, confirme os atributos em cada tag `clicutcl-*.js` e confirme que `window.ClickTrail` existe antes de enviar um formulário. Testado com testes unitários, ainda não com os plugins de otimização instalados. Todos os nomes de filtro estão na [referência de integrações](docs/reference/INTEGRATIONS.md).

A versão atual é a 2.0.0, no GitHub e no WordPress.org. O histórico está no [changelog](changelog.txt).

## Instalação

### Antes de começar

Você não precisa ativar tudo no primeiro dia. Uma configuração para formulários ou WooCommerce funciona sem entrega server-side.

- Se você só quer a atribuição dentro dos formulários ou do WooCommerce, deixe a entrega server-side desligada.
- Se o seu site já carrega o Google Tag Manager, não preencha o container ID de novo no ClickTrail.
- Se você usa Gravity Forms, WPForms, Everest Forms, Formidable Forms ou Forminator, adicione antes do teste os campos ocultos `ct_*` que quer guardar. Settings > Forms > Form field setup adiciona um conjunto padrão a um formulário por vez (não no WPForms Lite nem no Everest Forms).
- Se o seu site exige consentimento, decida se a fonte do consentimento será o ClickTrail ou a plataforma de consentimento que você já usa.

### Configuração inicial recomendada

1. Instale o plugin em Plugins > Adicionar novo plugin, ou envie-o para `/wp-content/plugins/click-trail-handler/`.
2. Ative o plugin e abra `ClickTrail > Settings`.
3. Em `Capture`, mantenha a atribuição ligada, escolha um período de retenção que cubra o seu ciclo de venda (90 dias por padrão; dados de campanha mais antigos são apagados em lotes diários, inclusive os salvos em pedidos), defina Cookie scope como Registrable domain se os visitantes passam entre `www`, o domínio sem `www` e outros subdomínios, deixe **Re-issue the attribution cookie from the server** ligado (o seu cache ou firewall não pode bloquear nem guardar em cache `POST /wp-json/clicutcl/v2/cookie-refresh`) e ative a continuidade entre domínios só se os visitantes passarem por domínios que você aprova.
4. Em `Forms`, ligue apenas as integrações que você usa. O Fluent Forms guarda a atribuição com cada envio sozinho (adicione campos Hidden com Name Attribute `ct_<chave>` para vê-la na entrada e na exportação); o Contact Form 7 preenche as tags `ct_*` que o formulário ou o e-mail referenciar. Nos outros plugins de formulário, adicione os campos `ct_*` que quiser, como `ct_ft_source`, `ct_lt_source` ou `ct_gclid` (o clique mais recente; `ct_ft_gclid` e `ct_lt_gclid` fixam um toque). [Campos de formulário](#campos-de-formulário) mostra como cada plugin marca esses campos. Todos os adaptadores atualizam esses campos a partir do cookie enviado junto com o formulário, então um envio na página de entrada guarda o clique daquela visita.
5. Em `Events`, deixe os eventos do navegador ligados só se quiser pushes para o `dataLayer` e eventos no site. Ative os eventos de vitrine do WooCommerce só se quiser `view_item`, `view_item_list`, `view_cart`, `add_to_cart`, `remove_from_cart` e `begin_checkout`. Ative o contrato enriquecido de `dataLayer` do WooCommerce só se quiser `event_id` e `user_data` sensível a consentimento no GTM. Preencha o container ID do GTM só se o site ainda não carrega o GTM. Mude para o modo de compatibilidade com sGTM quando quiser uma URL de servidor de tags, entrega do script em primeira parte ou um caminho de loader personalizado, e rode as verificações de prévia.
6. Em `Privacy`, se houver exigência de consentimento, ative o modo de consentimento e escolha a fonte e o modo antes de colocar em produção. Em `Delivery`, deixe a entrega server-side desligada até ter um coletor, sGTM ou endpoint de publicidade pronto.
7. Abra `ClickTrail > Diagnostics` e rode as verificações que se aplicam, principalmente Endpoint Test, Conflict Scan e Woo Order Trace Lookup.

### Como validar que está funcionando

1. Abra uma janela anônima. O ClickTrail mantém as visitas que você faz logado como administrador fora do cookie de atribuição, então um teste no navegador em que você está logado não mostra o que um visitante recebe.
2. Acesse o site com um link de teste, como `?utm_source=test&utm_medium=cpc&utm_campaign=clicktrail-install-check`.
3. Navegue para outra página e depois envie um formulário configurado ou faça um pedido de teste no WooCommerce.
4. Confira o que ficou salvo:
   - o envio do formulário ou o pedido do WooCommerce tem os valores da campanha
   - `ClickTrail > Conversions` lista a conversão com origem, mídia e campanha (ainda não lançado; está na `main`)
   - com Events ligado, os eventos do navegador aparecem no preview do GTM ou no `dataLayer`
   - com Delivery ligado, Diagnostics e Logs mostram atividade de entrada ou de entrega

### Rollout padrão recomendado

Comece por `Capture` e pelas integrações de formulário ou WooCommerce que você já usa. Adicione `Events` quando quiser sinais do navegador no GTM. Adicione `Delivery` só quando estiver pronto para enviar dados a um coletor ou endpoint de publicidade.

### Campos de formulário

Cada plugin de formulário marca um campo do ClickTrail de um jeito. Use qualquer chave que o ClickTrail preenche, por exemplo `ct_lt_source`, `ct_lt_campaign`, `ct_gclid` ou `ct_source_summary`.

| Plugin | Como adicionar um campo |
|---|---|
| Fluent Forms | Nada obrigatório: o ClickTrail guarda a atribuição com cada envio. Para vê-la na entrada e na exportação CSV, adicione campos Hidden com Name Attribute `ct_<chave>`. |
| Contact Form 7 | `[hidden ct_gclid]` no formulário, ou `[ct_gclid]` no e-mail. Só as tags que você escrever são preenchidas. |
| Gravity Forms | Campo Hidden, "Allow field to be populated dynamically", nome do parâmetro `ct_<chave>`; ou Connect em Form field setup. |
| WPForms | Campo Hidden (Pro) com a classe CSS `ct_<chave>`, ou Connect. Lite: um campo de Texto de Linha Única com essa classe CSS, oculto por CSS. |
| Formidable Forms | Campo Hidden cuja Field Key seja `ct_<chave>`, ou Connect. |
| Forminator | Campo Hidden com a classe CSS personalizada `ct_<chave>`, ou Connect. |
| Everest Forms | Campo Hidden com o rótulo `ct_<chave>` (ou com essa classe CSS). |
| MetForm | Campo oculto com o nome `ct_<chave>`. |
| Elementor Forms (Pro) | Campo oculto cujo ID seja `ct_<chave>`. Sem ele, o ClickTrail ainda guarda a atribuição no próprio registro do envio. |
| JetFormBuilder | Campo Hidden cujo Form field name seja `ct_<chave>`. |
| Kadence Blocks Forms (bloco Advanced Form) | Campo Hidden cujo Field Name seja `ct_<chave>`. |
| SureForms | Campo de texto com o rótulo `ct_<chave>`, oculto por CSS (o campo Hidden é só do Pro). |
| Ninja Forms | Nada a fazer; a atribuição fica guardada junto com o envio. |

O cartão Automação e acesso de agentes também fica na aba `Delivery` (Entrega). Ele é independente do envio server-side: ligar ou desligar o acesso remoto somente leitura não envia dados a nenhum collector, e o WP-CLI não precisa de configuração.

## Tutoriais

- [Atribuição em formulários](docs/tutorials/01-lead-form-attribution.md)
- [Atribuição de pedidos WooCommerce](docs/tutorials/02-woocommerce-order-attribution.md)
- [Consentimento e eventos no navegador](docs/tutorials/03-consent-and-events.md)

## Acesso de agentes e automação

A partir da 2.0.0, scripts e agentes podem ler o estado do ClickTrail por onze operações somente leitura (status, doctor, saúde do rastreamento e do envio, verificação de consentimento, integrações, inspeção de formulários, resumo de atribuição, lista de conversões, compatibilidade, plano de reparo). Todas exigem um administrador (`manage_options`), e nenhuma altera o site.

- **WP-CLI**: comandos `wp clicktrail` com saída JSON (`--format=json`) e códigos de saída 0 / 1 / 2, por exemplo `wp clicktrail doctor --fail-on=attention`. Veja [docs/reference/WP-CLI.md](docs/reference/WP-CLI.md).
- **Abilities API do WordPress (WordPress 6.9+)**: abilities somente leitura, registradas só depois que um administrador liga **ClickTrail > Configurações > Entrega > Automação e acesso de agentes** (em inglês, Automation & agent access). O acesso remoto vem desligado, também depois de uma atualização. No WordPress 6.5 a 6.8 o ClickTrail não adiciona nada para isso. Veja [docs/reference/ABILITIES.md](docs/reference/ABILITIES.md).
- **Planos de reparo**: propostas com um diff antes/depois; nada é aplicado. Uma pessoa faz cada mudança, em geral nas telas de administração do ClickTrail; algumas propostas apontam para um construtor de formulários, outro plugin ou o código do site, e algumas indicam uma chave de opção que ainda não tem controle no admin.
- **Site Health**: verificações adicionais do ClickTrail e uma seção ClickTrail em Ferramentas > Saúde do site > Informações.

Os dados que um agente lê saem do site para o host do agente e para o provedor do modelo. A lista de conversões e o resumo de atribuição são dados próximos de dados pessoais. Essas superfícies foram testadas com dublês de teste (unit doubles); ainda não rodaram em um site real, e a exposição por adaptadores MCP ou `wp ability run` segue não testada. Detalhes (em inglês): [docs/guides/SECURITY-PRIVACY.md](docs/guides/SECURITY-PRIVACY.md#agent-and-automation-access).

## Skills para agentes

O ClickTrail tem skills para agentes: arquivos de instrucoes que dizem a um agente de IA como verificar um site com as operacoes somente leitura do ClickTrail (status, doctor, resumo de atribuicao e as demais) via WP-CLI ou a Abilities API do WordPress. Eles nao contem codigo, mandam o agente usar apenas operacoes somente leitura e nao alteram o site; qualquer mudanca fica com uma pessoa. Eles nao fazem parte do zip do plugin. Leia [skills/README.md](skills/README.md) no repositorio ou baixe `clicktrail-skills-<versao>.zip` na [pagina de releases do GitHub](https://github.com/vizuh/click-trail-handler/releases) (a partir da 2.0.0).

## Documentação do repositório

- [Playbook de implementação](docs/guides/IMPLEMENTATION-PLAYBOOK.md)
- [Índice da documentação técnica](docs/README.md)
- [Guia de contribuição](CONTRIBUTING.pt-BR.md)
- [Referência de integrações](docs/reference/INTEGRATIONS.md)
- [Guia de texto e voz](docs/guides/COPY-AND-VOICE-GUIDE.md)
- [Changelog completo](changelog.txt)
- [Readme do WordPress.org](readme.txt)
- [Roadmap de posicionamento competitivo e aquisição](docs/guides/COMPETITIVE-POSITIONING-AND-ACQUISITION-ROADMAP-2026-08-22.md)

## Notas sobre a arquitetura atual

- A interface pública do admin não usa mais a terminologia "Tracking v2".
- Internamente, parte das configurações ainda fica na option `clicutcl_tracking_v2` por compatibilidade.
- O controlador legado de logs da API v1 foi removido; `clicutcl/v2` é o único namespace REST ativo. Veja a [referência da API REST](docs/reference/REST-API.md).

## Licença

GPL-2.0-or-later. Veja [LICENSE](LICENSE).
