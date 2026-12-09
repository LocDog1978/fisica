# Sincronização do quadro de horários

Implementação local validada em 09/12/2026. A planilha oficial foi apenas consultada.

## Fonte e regras preservadas

- Planilha: https://docs.google.com/spreadsheets/d/1buaxPsdWUCCfy7bFeWKP3UtI6fDviGYcNRl2GEngn2U/edit?gid=127475738#gid=127475738
- Somente a aba `gid=127475738`, atualmente **6º período**, semestre **2026/2**. Os demais períodos do antigo JSON não pertencem à nova fonte selecionada.
- A exportação XLSX permite ler os valores, as coordenadas e as 199 mesclagens reais. A grade está em A:U; a tabela auxiliar está em Y:AG. Não se utiliza CSV, que perde as mesclagens.
- Cada par sala/disciplina sob um cabeçalho de dia gera uma ocorrência por bloco de horário. O professor ocupa a linha seguinte do mesmo bloco. Os limites dos blocos vêm das mesclagens e os horários vêm das células da planilha, sem uma tabela de horários codificada.
- A grade semanal determina as aulas, salas, professores e turmas; a tabela auxiliar associa códigos por correspondência inequívoca do nome. A tabela auxiliar repete dados da grade e não gera cópias adicionais das aulas.
- `Turma 1 - 3` permanece como está na fonte. Não se criam três aulas a partir de uma única célula compartilhada. Teoria e laboratório permanecem separados.
- Na leitura conferida, há **48 ocorrências**, 10 nomes de aula (incluindo teoria/laboratório) e 9 códigos de disciplina. Não há datas específicas nem observações nas aulas da fonte atual; esses valores permanecem vazios.
- A identidade de cada ocorrência considera todos os seus campos e um contador de multiplicidade. Mesmo duas ocorrências com campos idênticos sobrevivem. A coordenada original fica disponível para auditoria.
- Mantidos: grade semanal, ordenação por dia/início/disciplina, busca textual, filtros de período/dia/turno, limpeza de filtros, cores, tipografia, componentes e regras responsivas. O CSS original não foi alterado. Códigos e eventuais datas/observações usam os mesmos elementos de texto dos cartões.

## Atualização e disponibilidade

- Endpoint público de leitura: `GET /index.php/wp-json/fisica/v1/horarios` (a URL é gerada por `rest_url`, respeitando a configuração do WordPress).
- O navegador consulta a cada **30 segundos**. Também consulta ao recuperar a conexão e ao retornar à aba. Atualizações mantêm filtros, foco e rolagem horizontal. Há timeout e bloqueio de requisições sobrepostas no navegador.
- Cache persistente no banco WordPress, em uma opção sem autoload, exclusivo desta planilha/aba. Intervalo mínimo de **30 segundos entre consultas ao Google** compartilhado entre todos os visitantes. Uma trava MySQL/MariaDB `GET_LOCK` evita downloads simultâneos; leitores recebem a última versão válida durante a atualização.
- A atualização acontece durante o uso do quadro, sem cron, novas publicações ou edição do código. Consulta periódica foi escolhida porque a leitura pública não fornece um webhook de alterações, e a planilha oficial não deve ser modificada para instalar scripts.
- Exportação completa é validada antes da troca atômica de uma única opção. HTTP de erro, tela de autenticação, arquivo truncado, XML inválido, erros de célula e estrutura ambígua preservam o último quadro válido. Um quadro totalmente vazio precisa de duas leituras completas consecutivas para confirmar a exclusão de todas as aulas.
- As respostas do endpoint usam `Cache-Control: no-store`; as requisições incluem um parâmetro variável e o navegador usa `cache: no-store`. A versão muda com os dados, permitindo evitar redesenhos quando não houve alteração.
- Falhas são registradas com `error_log`, prefixo `[fisica-horarios]`, no destino configurado pelo PHP/WordPress. A recuperação é automática. A interface informa quando exibe a versão anterior durante uma falha.
- A fonte é pública: não há credenciais ou dependências novas. A leitura XLSX usa o PclZip distribuído com o WordPress. O JSON estático antigo permanece no repositório, mas não é carregado nem serve de fallback.
- Sem uma primeira leitura válida ainda não existe uma versão anterior para exibir; a página informa a espera e tenta novamente automaticamente. Após a primeira sincronização, o cache persiste entre acessos e reinícios.
- Mudanças incompatíveis na estrutura da grade são rejeitadas e registradas, em vez de adivinhar relações entre células. A reorganização de linhas, blocos e colunas que conserva os cabeçalhos e as mesclagens reconhecíveis foi coberta pelos testes.

## Validação executada

- `C:/xampp/php/php.exe custom/tests/horarios-sheets.php tmp-horarios-source.xlsx`: **126 verificações aprovadas**, incluindo conferência independente das 48 ocorrências com os textos originais, dias, turmas, códigos, salas, professores e horários. O argumento opcional é uma exportação XLSX obtida em leitura da fonte oficial; sem ele, os testes simulados são inteiramente locais.
- `custom/tests/horarios-browser.html`, servido pelo Apache local e executado no Chrome headless: **26 verificações em cada uma das larguras 1440, 768 e 390 px**, totalizando **78**. A fonte HTTP é simulada; a planilha oficial não é modificada.
- Simulados: alteração de disciplina/turma/professor/sala/horário/dia/data/observação, inclusão, exclusão individual e total, ocorrências idênticas e simultâneas, reposicionamento da grade, cache, concorrência, falha de rede, HTTP 503, HTML no lugar do XLSX, exportação truncada, recuperação e resposta inválida no navegador.
- Página real local (`?page_id=299`): **48 cartões renderizados**, 48 IDs distintos e endpoint HTTP 200 com dados recebidos do Google Sheets. Segunda leitura real confirmou atualização de `checked_at`. Nenhuma data foi inventada.
- Verificados: PHP sem erros de sintaxe; filtros e limpeza; foco e seleção preservados durante atualizações; escape de conteúdo da planilha; mesmas regras responsivas, tipografia e cores; ausência de transbordamento da página nas três larguras; CSS inalterado.
- Nenhuma outra página, menu, cabeçalho, rodapé, carrossel, configuração global ou conteúdo da planilha oficial foi editado. Esta implementação não executa publicação em produção.

## Arquivos

- `wp-content/themes/hello-elementor/includes/class-fisica-horarios-sheets.php`: leitura, validação, cache, trava e endpoint.
- `wp-content/themes/hello-elementor/shortcodes/12-horarios-interativos.php`: endpoint e última versão válida disponibilizados ao quadro existente.
- `wp-content/themes/hello-elementor/assets/js/fisica-horarios-interativos.js`: atualização automática e preservação do estado da interface.
- `custom/tests/horarios-sheets.php`, `custom/tests/horarios-browser.html`, `custom/tests/horarios-browser.js`: regressões e simulações.
- Este documento: mecanismo, mapeamento e evidências de validação.
