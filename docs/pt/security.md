# 🔐 Segurança e Privacidade

- Controle de acesso baseado em capabilities
- Validação no servidor do tempo de recarga e limites
- Proteção com `require_sesskey()`
- Compatível com a API externa do Moodle
- Participação no ranking com controle de privacidade
- Página de Uso e Diagnóstico: só números agregados, contados no próprio site — nada é enviado para fora dele. A limpeza salva antes uma cópia JSON dos registros apagados, que contém dados pessoais (identificadores de usuários e XP), em `moodledata/block_playerhud/orphan_backups/`; ela é apagada automaticamente após 30 dias, antes se um administrador a apagar pela página, e quando o plugin é desinstalado

### 🔑 Onde as chaves de IA ficam

* As **chaves pessoais** (de cada professor) ficam nas preferências desse professor; as **chaves do site**, nas
  configurações do plugin. As duas são guardadas **criptografadas com a chave de criptografia do site**
  (`\core\encryption` do Moodle).
* Uma chave salva nunca é exibida de novo: o formulário do professor só diz se há uma salva, e as configurações
  do site mostram "(Definido e criptografado)" com um botão de editar. A chave do site não pode mais ser revelada
  na tela.
* A atualização a partir de uma versão anterior criptografa as chaves já guardadas. Se o upgrade rodar pela linha
  de comando num site que ainda não tem chave de criptografia, nada muda nesse momento, e cada chave é
  criptografada na primeira vez que uma página do site a usa. A linha de comando nunca cria a chave de
  criptografia.
* Um backup de curso que inclui usuários leva as chaves dos professores **criptografadas**. Restauradas em outro
  site, elas não podem ser lidas lá: o professor vê "Salva, mas não pode ser usada — salve de novo".
* **Ao mover ou restaurar o site inteiro**, leve junto a chave de criptografia do site: `secret/key` no diretório
  de dados, ou `$CFG->secretdataroot`, se definido. Copiar o diretório de dados inteiro já faz isso. Sem ela, as
  chaves guardadas não podem ser lidas e precisam ser salvas de novo; nada mais quebra.
* A exportação de dados do titular diz que há uma chave pessoal armazenada, nunca a chave em si.

### 🛠️ Controles do administrador

* **Permitir chaves de IA pessoais** (ligado por padrão) e a ação autorizada `block/playerhud:usepersonalkey`
  (professores com permissão de edição e gerentes) decidem se as chaves salvas no PlayerHUD são usadas. A ação
  autorizada pode ser recusada por papel, por curso ou por bloco. As chaves salvas na Central de IA seguem as
  configurações da própria Central.
* **Chaves de IA pessoais salvas** (link nessa configuração): conta as chaves salvas por provedor e apaga todas
  depois de uma confirmação. Não mostra professor nem chave, e a exclusão fica registrada no log do site.
* **Retenção do log de IA** (365 dias por padrão; 0 mantém tudo): uma tarefa agendada apaga as entradas mais
  antigas.
* **Administração do site → Relatórios → Verificações de segurança** mostra quantas chaves ainda não estão
  criptografadas ou não podem ser lidas.

### 🧾 O que fica registrado

* **Log de IA** (`block_playerhud_ai_logs`): o que foi gerado, por quem e com qual provedor, para o relatório de
  IA e a página de diagnóstico. Fica guardado pelo prazo de retenção acima.
* **Pedidos de IA que falham** vão para o log padrão do Moodle: o provedor, o nível da chave, quanto tempo levou
  e a mensagem de erro do próprio provedor. Nunca o prompt nem a chave. Ficam guardados pelo prazo definido nas
  configurações de log do site.

## 🔎 Divulgação de Serviço de Terceiros

O PlayerHUD inclui recursos opcionais de IA: um **Gerador de Conteúdo** (itens, capítulos, backstories de classes) e um **Assistente Game Master** (chat conversacional para professores que também pode acionar ações no jogo).

### O recurso de IA é obrigatório?

Não. O plugin funciona de forma completa sem qualquer serviço externo.
Todo o conteúdo pode ser criado manualmente dentro do Moodle.
Os recursos de IA são ferramentas de produtividade — o assistente exige confirmação antes de salvar qualquer coisa.

### Cadeia de Provedores de IA

O PlayerHUD seleciona o provedor de IA **nível por nível**, seguindo a escada compartilhada do ecossistema PlayerGames. Uma chave explicitamente configurada sempre prevalece sobre o padrão institucional; o `core_ai` fica na base.

**Escada de resolução (maior prioridade primeiro):**

| Nível | Origem |
|-------|--------|
| 1 | **Chave pessoal própria** — chave do professor cadastrada no PlayerHUD (aba *Configurações* → Chaves de API) |
| 2 | **Chave pessoal do hub** — chave do professor cadastrada no **local_aihub** (se instalado) |
| 3 | **Chave de site própria** — chave cadastrada pelo admin nas configurações do PlayerHUD |
| 4 | **Chave de site do hub** — chave cadastrada pelo admin nas configurações do **local_aihub** (se instalado) |
| 5 | **Moodle `core_ai`** — provedores configurados em *Administração do site → IA → Provedores de IA*. Nenhuma chave armazenada no PlayerHUD. |

**Nível primeiro, não provedor primeiro.** Cada nível acima é avaliado como um todo: o primeiro nível que contiver *qualquer* chave é usado exclusivamente. Assim, a chave pessoal do professor (nível 1) sempre prevalece sobre uma chave do hub (nível 2) — mesmo que a chave do hub seja de um provedor de maior prioridade. Por exemplo, a chave de endpoint personalizado do professor não é substituída por uma chave Gemini que esteja no hub. O `core_ai` é consultado apenas quando nenhum nível possui uma chave.

**Dentro do nível escolhido**, os provedores diretos são testados na ordem Gemini → Groq → OpenAI-compatível (a primeira chave encontrada é usada; se a chamada falhar, o próximo é tentado).

**A opção do curso vem antes de todos os níveis.** Onde um curso desligou "Permitir ferramentas de IA para este curso" (Moodle 5.1+), as ferramentas de IA não são oferecidas ali e o servidor recusa um pedido de geração ou do assistente antes de escolher um nível, então nenhuma chave, a do AI Hub incluída, e nenhum provedor do `core_ai` recebe nada — mesmo numa chamada direta ao web service.

Isso também significa: se o professor configurou sua própria chave no hub PlayerGames, o PlayerHUD a utiliza automaticamente — sem necessidade de recadastrar no PlayerHUD.

### Provedores diretos suportados

- **Google Gemini** — https://ai.google.dev/
- **Groq** — https://console.groq.com/
- **APIs compatíveis com OpenAI** — Qualquer provedor que siga o formato da API OpenAI (ex.: OpenRouter, modelos locais via LM Studio, proxy Ollama, etc.)

Esses serviços seguem seus próprios termos de uso e políticas de privacidade.

### Como obter a chave de API

As chaves de API devem ser criadas diretamente no site oficial do provedor:

- Google Gemini: https://ai.google.dev/
- Groq: https://console.groq.com/
- APIs compatíveis com OpenAI: consulte a documentação do provedor específico

Gemini e Groq atualmente oferecem planos gratuitos, porém as políticas de preços podem variar conforme o volume de uso.

O PlayerHUD não fornece chaves de API.

### Onde a chave é configurada

As chaves de API podem ser configuradas por qualquer uma das seguintes origens (em ordem decrescente de prioridade):

1. **Chave pessoal no PlayerHUD** — configurada individualmente por cada professor na aba *Configurações* do painel de gerenciamento.
2. **Chave pessoal na Central de IA** — configurada pelo professor em *local_aihub → Minhas chaves de IA* (se o hub estiver instalado).
3. **Chave de site no PlayerHUD** — configurada pelo admin em *Administração do site → Plugins → Blocos → PlayerHUD*.
4. **Chave de site na Central de IA** — configurada pelo admin nas configurações do *local_aihub* (se o hub estiver instalado).
5. **Moodle `core_ai`** — configurado pelo admin em *Administração do site → IA → Provedores de IA* (nenhuma chave armazenada no PlayerHUD; consultado apenas quando nenhuma das origens acima tiver chave configurada).

### Transmissão de dados

Quando o recurso de IA é utilizado, os prompts informados são enviados ao provedor selecionado para processamento.

O plugin:
- Não armazena prompts nem histórico de conversa (o histórico do chat é apenas da sessão, no navegador)
- Não armazena respostas brutas da IA
- Apenas salva os objetos do jogo criados dentro do Moodle (itens, missões, capítulos)

Nenhuma comunicação externa ocorre sem ativação explícita de um recurso de IA.

**Nenhum dado de estudante é acrescentado a um prompt.** O que chega ao provedor é o texto do próprio professor e
o conteúdo de jogo do curso (nome do curso, itens, missões). Um teste automatizado monta todos os prompts que o
plugin pode enviar, num curso cujos estudantes têm nome, e-mail, XP e itens, e falha se algum desses dados
aparecer. O que o professor digita é enviado como foi digitado, então dados pessoais de estudantes não devem ser
colados num prompt.

O provedor pode estar fora do Brasil, e alguns provedores podem usar o conteúdo recebido para melhorar seus
serviços, especialmente em planos gratuitos: consulte os termos de uso e a política de privacidade do provedor
escolhido.

**A conformidade com leis de proteção de dados, como a LGPD ou o GDPR, é responsabilidade da instituição que opera
o site.** O PlayerHUD oferece os controles descritos nesta página.

### Credenciais de Demonstração

Não aplicável — o PlayerHUD não exige nenhuma credencial para instalar ou usar. Todo recurso
de IA é totalmente opcional e o bloco funciona plenamente sem nenhuma chave configurada.
