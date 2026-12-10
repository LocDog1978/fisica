# Sincronização do quadro de horários

Validação local em 10/12/2026. A planilha oficial foi apenas consultada; não houve publicação em produção.

## Fonte e cobertura

Planilha oficial: https://docs.google.com/spreadsheets/d/1buaxPsdWUCCfy7bFeWKP3UtI6fDviGYcNRl2GEngn2U/edit?gid=127475738#gid=127475738

A integração lê a exportação XLSX completa desse documento, sem restringir a leitura ao `gid` do link inicial. A cada sincronização, descobre novamente as abas de períodos (incluindo veteranos), Eletivas, Eng, Qui_Eng, Mat_Com e Geo_Oce_Bio. Não há uma lista estática de aulas no código. Abas de referência, PPGF e listas auxiliares não geram aulas.

Na conferência, foram identificadas 20 abas solicitadas e 815 ocorrências:

| Aba | Ocorrências |
|---|---:|
| 1º período | 54 |
| 1º período veteranos | 32 |
| 2º período | 48 |
| 3º período | 46 |
| 4º período | 24 |
| 5º período | 34 |
| 6º período | 48 |
| 7º período | 42 |
| 8º período | 28 |
| Eletivas-DFT | 25 |
| Eletivas-DFAT | 25 |
| Eletivas-DEQ | 24 |
| Eletivas-DFNAE | 20 |
| Eng-1 | 55 |
| Eng-2 | 63 |
| Eng-3 | 88 |
| Eng-4 | 28 |
| Qui_Eng | 33 |
| Mat_Com | 52 |
| Geo_Oce_Bio | 46 |
| **Total** | **815** |

O nome original da aba identifica `periodo` nos registros e no filtro existente. Os valores acima documentam a conferência; não alimentam o quadro.

## Leitura e integridade

- Cabeçalhos de dias e mesclagens determinam dinamicamente a largura da grade, os pares sala/disciplina e as linhas de horário/professor. O catálogo auxiliar pode estar em colunas diferentes em cada aba. Não se presume que a coluna Y seja sempre o catálogo.
- Foram conferidas as 4.095 mesclagens das abas selecionadas. Dentro das grades, fora dos cabeçalhos, as mesclagens são os pares verticais de linhas de sala/horário esperados; não há mesclagens atravessando múltiplos tempos ou múltiplos pares de disciplinas.
- Cada célula de aula gera uma ocorrência para seu tempo oficial. Repetições legítimas são preservadas. Os IDs consideram os campos da aula, incluindo o período, e um contador de multiplicidade; coordenadas iguais em abas diferentes não sobrescrevem registros.
- O catálogo associa códigos somente por correspondência inequívoca do nome, uniformizando espaços, caixa e acentos e reconhecendo os sufixos Teo./Lab. Os prefixos FIS, CAP, IME e QUI presentes na fonte são preservados. Códigos explícitos nas células de Monografia prevalecem sobre nomes ambíguos do catálogo.
- No 7º período, uma célula compartilhada informa explicitamente Mecânica Quântica I A e Física Quântica em linhas distintas. Os dois códigos correspondentes do catálogo permanecem disponíveis no mesmo registro, sem duplicar seus seis tempos de aula. O texto original continua armazenado para auditoria.
- Professores, turmas compartilhadas, salas, códigos, datas e observações são preservados conforme a fonte. Não se inventam datas, professores ou divisões de turmas.
- A validação é integral: uma aba solicitada ausente no arquivo, XML inválido, conteúdo fora dos horários reconhecidos ou erro de estrutura impede a substituição do conjunto inteiro. A exclusão real de uma aba reconhecida na planilha remove somente suas próprias ocorrências na próxima exportação válida.

## Blocos individuais e ordenação preservada

Cada tempo mantém seu cartão individual original. As funções de renderização dos cartões, formação de sequências e ordenação permaneceram iguais às da última correção. Não foram criados componentes ou contadores visuais.

A ordenação identifica sequências com mesmo nome, código, turma, professor, sala, período e dia/data. Dentro da sequência, os tempos ficam em ordem cronológica, imediatamente um após o outro. As sequências são ordenadas por seu primeiro horário. Tempos espaçados formam sequências separadas e seguem a ordem cronológica normal, sem agrupamento forçado.

A consecutividade continua exigindo término igual ao início seguinte ou coincidência exata com tempos oficiais adjacentes, numerados em sequência no mesmo turno. Não existe tolerância em minutos. Os metadados de horários agora são fornecidos por aba em `slots_por_periodo`; o adaptador consulta a definição da respectiva categoria, conservando a regra. As 20 abas atuais informam os mesmos 17 tempos oficiais. Uma futura alteração dos horários de uma categoria não modifica a definição das outras.

As mesmas regras atendem todos os dias, a grade completa e todos os filtros/pesquisas. O filtro de período/grupo recebe automaticamente os nomes das 20 abas. A busca por disciplina/código continua incluindo as ocorrências vinculadas ao código, e os filtros de professor, sala, dia e turno mantêm seu comportamento.

## Sincronização e disponibilidade

- Endpoint público de leitura: `fisica/v1/horarios`, pela URL gerada por `rest_url` do WordPress.
- O navegador consulta a cada **30 segundos**, ao recuperar a conexão e ao retornar à aba. Pesquisa, filtros, foco e rolagem são preservados.
- Um único download da planilha completa atende todas as categorias. O cache persistente, sem autoload, é compartilhado entre os visitantes e conserva o intervalo mínimo de 30 segundos entre tentativas. A chave anterior do cache foi mantida para preservar a última leitura válida durante a transição.
- A trava MySQL/MariaDB `GET_LOCK` evita downloads simultâneos. Somente depois da leitura e validação de todas as abas solicitadas a opção de cache é substituída atomicamente. A falha em uma categoria não produz uma atualização parcial das demais.
- Falhas de rede, HTTP, arquivo truncado, XML ou estrutura preservam a última versão válida e são registradas com o prefixo `[fisica-horarios]` no log PHP/WordPress. A recuperação é automática. Uma exportação completamente vazia exige duas confirmações consecutivas.
- Respostas usam `Cache-Control: no-store`; o navegador usa `cache: no-store` e parâmetro variável. A versão reflete o conjunto completo, incluindo os metadados de cada aba.
- O limite de leitura descompactada foi ampliado de 20 para 32 MiB, pois a exportação completa atual possui 21.000.192 bytes descompactados e ultrapassa o limite anterior. O limite do download continua em 5 MiB; a exportação atual possui aproximadamente 2,6 MiB.
- A integração usa o PclZip distribuído com o WordPress, sem novas dependências, credenciais ou chaves no frontend. Não instala scripts na planilha oficial. O JSON estático antigo não é carregado nem usado como fallback.

## Divergências da fonte preservadas

Na aba Eletivas-DFAT, duas identificações da grade diferem do catálogo:

- **Ciência e Cultura numa perspectiva histórica e suas implicações para o ensino de ciências**: o catálogo usa “históricas”. Quatro ocorrências mantidas.
- **Tópicos Especiais de Física BII**: o catálogo usa “Tópicos Especiais de Física B2”. Seis ocorrências mantidas.

Essas dez aulas são exibidas com os nomes, horários, professores e salas originais. O campo de código permanece vazio, pois a associação exigiria presumir uma equivalência entre os nomes. Nenhuma dessas ocorrências foi omitida. A conferência não identificou sobreposições da mesma disciplina/turma dentro de uma aba.

## Validação executada

- `C:/xampp/php/php.exe custom/tests/horarios-sheets.php "$env:TEMP/fisica-horarios-all.xlsx" "$env:TEMP/fisica-horarios-all-api.json"`: **1.713 verificações aprovadas**. Inclui auditoria independente das células das 20 abas, todos os campos das 815 ocorrências, códigos explícitos e de catálogo, 4.095 mesclagens, definições de horários por aba e correspondência integral entre a exportação e o endpoint WordPress real.
- Os testes PHP simulam alterações em todas as categorias, inclusão/exclusão de aulas, inclusão/exclusão/reordenação de abas, variações dos horários oficiais entre categorias, códigos IME/QUI/Monografia, células compartilhadas, falhas, concorrência, atualização atômica e recuperação. Não alteram a planilha nem inicializam o banco WordPress.
- `custom/tests/horarios-browser.html`: **94 verificações em cada largura 1440, 768 e 390 px**, totalizando **282**. Inclui as regressões da última ordenação e simulações das 20 categorias, atualização de sequências, preservação de filtros/foco/rolagem e definições oficiais de horário específicas de cada categoria.
- `custom/tests/horarios-browser.html?live=1`: **1.745 verificações por largura**, totalizando **5.235**, na página WordPress real. Confere 815 cartões individuais, campos originais, ordenação, os 20 filtros de período/categoria, códigos individuais e compartilhados, pesquisas e filtros de professor/sala/dia/turno.
- Endpoint real: 815 ocorrências, 20 abas, semestre 2026/2 e `stale: false`. Conferência direta confirmou que seus registros e metadados correspondem à exportação auditada.
- Comparação antes/depois confirmou que `orderedCards`, `blocksFor` e `card` permaneceram idênticas nesta ampliação. CSS e shortcode não foram modificados.
- Nenhuma outra página, menu, cabeçalho, rodapé, carrossel ou conteúdo da planilha oficial foi alterado.

## Arquivos desta ampliação

- `wp-content/themes/hello-elementor/includes/class-fisica-horarios-sheets.php`: exportação completa, seleção dinâmica de abas, leitura dos códigos e snapshot agregado.
- `wp-content/themes/hello-elementor/assets/js/fisica-horarios-interativos.js`: adaptação dos metadados de tempos oficiais por categoria, preservando a lógica de ordenação e renderização.
- `custom/tests/horarios-sheets.php`, `custom/tests/horarios-workbook.php`, `custom/tests/horarios-browser.js`: simulações e auditoria completa.
- Este documento: cobertura, regras, divergências da fonte e evidências de validação.
