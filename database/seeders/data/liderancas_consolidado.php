<?php

/**
 * Dataset consolidado de lideranças políticas (planilha "Lideranças
 * Consolidado") — 42 linhas de origem, 21 municípios da Bahia.
 *
 * Cada item representa 1 linha da planilha. `cargos` traz 1 nome de cargo
 * na maioria dos casos; nas 3 linhas com cargo composto ("X / Y") traz 2
 * nomes — o seeder gera 1 registro em `liderancas` por cargo do array.
 *
 * `id_municipio` já é o código IBGE resolvido (municipios.id_municipio) —
 * os nomes de município da planilha não batem exatamente com
 * `municipios.nome` (que tem sufixo " (BA)"), então não há lookup por nome
 * aqui. `data_nascimento` é `null` quando a planilha só tinha dia/mês (sem
 * ano) ou estava vazia. `instagram` está sem o `@` inicial. `observacao` é
 * só o texto extra da planilha (o marcador de idempotência é acrescentado
 * pelo seeder).
 *
 * Usado por LiderancasConsolidadoSeeder.
 */
return [
    ['nome' => 'Carlinhos Rabelo', 'id_municipio' => 2901007, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75998829090', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Madeira', 'id_municipio' => 2901007, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1976-05-15', 'telefone' => '75992289243', 'instagram' => 'ronaldomadeiraoficial', 'observacao' => null],
    ['nome' => 'Marquinhos', 'id_municipio' => 2901007, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1972-05-24', 'telefone' => '75998500055', 'instagram' => 'marcossampaio', 'observacao' => null],
    ['nome' => 'Zane Andrade', 'id_municipio' => 2901007, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1968-11-16', 'telefone' => '75991416578', 'instagram' => 'andradezane', 'observacao' => 'Irmã'],
    ['nome' => 'Sinho', 'id_municipio' => 2902302, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1968-09-28', 'telefone' => '75998172001', 'instagram' => 'sinhocanario', 'observacao' => null],
    ['nome' => 'Zé Sales', 'id_municipio' => 2902302, 'cargos' => ['Candidato a vice-prefeito'], 'data_nascimento' => '1977-12-13', 'telefone' => '75988190197', 'instagram' => 'josesalesleao', 'observacao' => null],
    ['nome' => 'Eduardo Vasconcelos', 'id_municipio' => 2904605, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1946-07-26', 'telefone' => null, 'instagram' => null, 'observacao' => null],
    ['nome' => 'Abel', 'id_municipio' => 2904852, 'cargos' => ['Vice-prefeito', 'Ex-prefeito'], 'data_nascimento' => '1966-07-22', 'telefone' => '75981073743', 'instagram' => 'abelcabaceiras', 'observacao' => null],
    ['nome' => 'Guito', 'id_municipio' => 2904852, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1945-05-01', 'telefone' => '75996817014', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Paulinho da Balsa', 'id_municipio' => 2904852, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1967-09-26', 'telefone' => '75981128652', 'instagram' => 'paulinhodabalsa', 'observacao' => null],
    ['nome' => 'Adelmo', 'id_municipio' => 2907301, 'cargos' => ['Candidato a vice-prefeito'], 'data_nascimento' => '1982-10-10', 'telefone' => '75999225710', 'instagram' => 'adelmocamposba', 'observacao' => null],
    ['nome' => 'Joel Neiva', 'id_municipio' => 2908309, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75981040635', 'instagram' => null, 'observacao' => 'ex Deputado - Acm Neto'],
    ['nome' => 'Nino Osana', 'id_municipio' => 2908309, 'cargos' => ['Candidato a vice-prefeito'], 'data_nascimento' => '1997-12-04', 'telefone' => '75991731277', 'instagram' => null, 'observacao' => 'Guilherme - empresário, Primo de Danilo do Gab'],
    ['nome' => 'Bune', 'id_municipio' => 2910305, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1980-09-03', 'telefone' => '75999130788', 'instagram' => 'bune_do_esporte', 'observacao' => null],
    ['nome' => 'Everaldo Caldas', 'id_municipio' => 2910305, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75981811080', 'instagram' => 'everaldocaldas11', 'observacao' => null],
    ['nome' => 'Robson', 'id_municipio' => 2910305, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1973-03-22', 'telefone' => '75998429650', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Zé Edson Andrade', 'id_municipio' => 2916856, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75983263838', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Adeilton Santos', 'id_municipio' => 2917805, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1970-11-30', 'telefone' => '75997122279', 'instagram' => 'adealmeida.1', 'observacao' => 'Adé'],
    ['nome' => 'Derá', 'id_municipio' => 2917805, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75991897356', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Edna', 'id_municipio' => 2917805, 'cargos' => ['Ex-vereador', 'Ex-vice-prefeito'], 'data_nascimento' => '1962-05-05', 'telefone' => '75992898364', 'instagram' => 'edna.pinho_', 'observacao' => null],
    ['nome' => 'Nai', 'id_municipio' => 2917805, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75999931303', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Robson', 'id_municipio' => 2917805, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1983-07-01', 'telefone' => null, 'instagram' => 'robsonreiss8', 'observacao' => 'Esposo de Catia'],
    ['nome' => 'Orlando Cardoso', 'id_municipio' => 2918704, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1976-07-27', 'telefone' => '73999149793', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Merinha do Ponto Chic', 'id_municipio' => 2922201, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1971-01-20', 'telefone' => '75988961067', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Wellington', 'id_municipio' => 2922201, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1961-10-01', 'telefone' => '75991327282', 'instagram' => 'wellingtonviieira', 'observacao' => null],
    ['nome' => 'Wilton', 'id_municipio' => 2922201, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1962-10-03', 'telefone' => '75982346495', 'instagram' => null, 'observacao' => 'Irmão de Wellington'],
    ['nome' => 'Miltinho', 'id_municipio' => 2922508, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1962-10-16', 'telefone' => '75999531919', 'instagram' => 'miltinhoalmeidajr', 'observacao' => null],
    ['nome' => 'Rodrigo', 'id_municipio' => 2922508, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1991-11-13', 'telefone' => '75998818000', 'instagram' => null, 'observacao' => 'Filho de Miltinho'],
    ['nome' => 'Zeca Braga', 'id_municipio' => 2924900, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1964-12-05', 'telefone' => '73999998840', 'instagram' => 'zecabragaoficial', 'observacao' => null],
    ['nome' => 'Nathan', 'id_municipio' => 2926608, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1955-10-15', 'telefone' => '75999739515', 'instagram' => 'nathanrp_', 'observacao' => null],
    ['nome' => 'Ricardo Maia', 'id_municipio' => 2926608, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1975-08-26', 'telefone' => '71996556370', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Moreninha', 'id_municipio' => 2928505, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => null, 'telefone' => '75999117931', 'instagram' => 'mariacardoso28', 'observacao' => null],
    ['nome' => 'Nego Doro', 'id_municipio' => 2928505, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1972-02-18', 'telefone' => '75999060833', 'instagram' => 'negodorooficial', 'observacao' => null],
    ['nome' => 'Vadinho', 'id_municipio' => 2928505, 'cargos' => ['Ex-vereador'], 'data_nascimento' => null, 'telefone' => '75999658368', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Luciano', 'id_municipio' => 2929602, 'cargos' => ['Candidato a vice-prefeito'], 'data_nascimento' => '1971-03-02', 'telefone' => '75983015818', 'instagram' => 'lucianoborges_', 'observacao' => null],
    ['nome' => 'Chiquinho', 'id_municipio' => 2929107, 'cargos' => ['Vice-prefeito', 'Ex-prefeito'], 'data_nascimento' => '1945-06-23', 'telefone' => '71999880758', 'instagram' => 'chiquinhoferreira.sf', 'observacao' => null],
    ['nome' => 'Gilson', 'id_municipio' => 2929404, 'cargos' => ['Ex-vice-prefeito'], 'data_nascimento' => '1985-12-06', 'telefone' => '75999662210', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Tete', 'id_municipio' => 2929404, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1953-10-08', 'telefone' => '75982622350', 'instagram' => 'tetebonfim13', 'observacao' => null],
    ['nome' => 'Robson Ferreira', 'id_municipio' => 2931905, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1974-06-10', 'telefone' => null, 'instagram' => 'robson_ferreia_oficial', 'observacao' => null],
    ['nome' => 'Fred', 'id_municipio' => 2932101, 'cargos' => ['Vice-prefeito'], 'data_nascimento' => '1980-02-10', 'telefone' => '75983533993', 'instagram' => 'haras2b', 'observacao' => null],
    ['nome' => 'Luis Carlos Assis', 'id_municipio' => 2933174, 'cargos' => ['Ex-vereador'], 'data_nascimento' => '1974-10-02', 'telefone' => '75988730808', 'instagram' => null, 'observacao' => null],
    ['nome' => 'Valtinho', 'id_municipio' => 2933174, 'cargos' => ['Ex-prefeito'], 'data_nascimento' => '1971-05-19', 'telefone' => '75999816255', 'instagram' => 'valter.lago', 'observacao' => null],
];
