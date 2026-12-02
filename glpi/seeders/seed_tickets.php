<?php

/**
 * Seeder de tickets (somente DEV).
 *
 * Uso (dentro do container):
 *   docker exec -u www-data glpi-web php /var/www/html/seeders/seed_tickets.php [quantidade] [--force]
 *
 * - Quantidade padrão: 170
 * - Todos os tickets criados recebem o prefixo "[SEED]" no nome.
 * - Sem --force, aborta se já existirem tickets [SEED].
 * - Notificações são desativadas durante a execução (nenhum e-mail enfileirado).
 */

if (PHP_SAPI !== 'cli') {
    exit("Execute apenas via CLI.\n");
}

$total = 170;
$force = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif (ctype_digit($arg)) {
        $total = (int) $arg;
    }
}

define('GLPI_ROOT', dirname(__DIR__));
define('GLPI_SKIP_UPDATE_CHECK', true);
include GLPI_ROOT . '/inc/includes.php';

global $DB, $CFG_GLPI;

// Sessão como usuário "glpi" (id 2)
$user = new User();
$user->getFromDB(2);
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
Session::initEntityProfiles(2);
Session::changeProfile(array_key_first($_SESSION['glpiprofiles']));
Session::loadEntity(0, true);

// Sem e-mails durante o seed
$CFG_GLPI['use_notifications']      = 0;
$CFG_GLPI['notifications_mailing']  = 0;

$prefix = '[SEED] ';

$existing = countElementsInTable('glpi_tickets', ['name' => ['LIKE', $prefix . '%']]);
if ($existing > 0 && !$force) {
    exit("Já existem $existing tickets [SEED]. Use --force para criar mais.\n");
}

// ---- Dados de apoio vindos do banco ----
$entities = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_entities'])), 'id');
$categories = array_column(iterator_to_array($DB->request([
    'SELECT' => 'id',
    'FROM'   => 'glpi_itilcategories',
    'WHERE'  => ['level' => ['>', 1]],
])), 'id');
if (!$categories) {
    $categories = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_itilcategories'])), 'id');
}
// Usuários por perfil (nomes reais dos perfis no banco). Prefere usuários do seed_users.php (login "seed.*").
$usersByProfile = static function (array $profileNames) use ($DB): array {
    $base = [
        'SELECT'     => 'glpi_users.id',
        'DISTINCT'   => true,
        'FROM'       => 'glpi_users',
        'INNER JOIN' => [
            'glpi_profiles_users' => ['ON' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']],
            'glpi_profiles'       => ['ON' => ['glpi_profiles_users' => 'profiles_id', 'glpi_profiles' => 'id']],
        ],
    ];
    $where = [
        'glpi_users.is_active'  => 1,
        'glpi_users.is_deleted' => 0,
        'glpi_profiles.name'    => $profileNames,
    ];
    $seed = array_column(iterator_to_array($DB->request($base + [
        'WHERE' => $where + ['glpi_users.name' => ['LIKE', 'seed.%']],
    ])), 'id');
    return $seed ?: array_column(iterator_to_array($DB->request($base + ['WHERE' => $where])), 'id');
};

// Solicitantes: perfil Padrão. Atribuídos: perfil Técnico.
$requesters = $usersByProfile(['Padrão']);
$techs      = $usersByProfile(['Técnico']);
if (!$techs) {
    fwrite(STDERR, "Aviso: nenhum usuário com perfil Técnico; usando o usuário glpi como atribuído.\n");
    $techs = [2];
}
if (!$requesters) {
    fwrite(STDERR, "Aviso: nenhum usuário com perfil Padrão; usando o usuário glpi como solicitante.\n");
    $requesters = [2];
}
$requestTypes = [1, 2, 3, 4, 6];

// ---- Conteúdo fictício ----
$titles = [
    'Ar-condicionado não está funcionando', 'Vazamento na pia da cozinha', 'Solicitação de segunda via de boleto',
    'Dúvida sobre reajuste do aluguel', 'Vistoria de desocupação', 'Troca de fechadura',
    'Interfone com defeito', 'Lâmpada queimada no corredor', 'Pedido de rescisão contratual',
    'Novo cliente interessado em locação', 'Avaliação de imóvel para venda', 'Infiltração no teto do quarto',
    'Portão da garagem emperrado', 'Cobrança duplicada na fatura', 'Atualização de dados cadastrais',
    'Solicitação de reparo no telhado', 'Internet do escritório instável', 'Impressora da recepção sem imprimir',
    'Pintura após desocupação', 'Contrato de compra e venda para revisão',
];
$contents = [
    'Cliente relata o problema desde ontem e solicita retorno com urgência.',
    'Solicitação aberta pelo requerente. Necessário agendar visita técnica.',
    'Favor verificar e informar prazo para resolução.',
    'Ocorrência registrada para acompanhamento da equipe responsável.',
    'Requerente aguarda contato para esclarecimentos adicionais.',
    'Problema recorrente, já houve atendimento anterior sem solução definitiva.',
];
$followups = [
    'Entrei em contato com o requerente e agendei atendimento.',
    'Aguardando retorno do cliente com mais informações.',
    'Visita técnica realizada, aguardando orçamento.',
    'Orçamento aprovado, serviço será executado esta semana.',
];
$solutions = [
    'Serviço executado e validado com o requerente.',
    'Problema corrigido. Requerente confirmou o funcionamento.',
    'Documentação enviada e dúvida esclarecida.',
];

// Distribuição de status: 1 novo, 2 atribuído, 5 solucionado, 6 fechado
$statusPool = array_merge(
    array_fill(0, 25, Ticket::INCOMING),
    array_fill(0, 35, Ticket::ASSIGNED),
    array_fill(0, 20, Ticket::SOLVED),
    array_fill(0, 20, Ticket::CLOSED)
);

$ticket   = new Ticket();
$created  = 0;
$failed   = 0;
$ids      = [];

for ($i = 1; $i <= $total; $i++) {
    $status  = $statusPool[array_rand($statusPool)];
    $daysAgo = random_int(0, 90);
    $date    = date('Y-m-d H:i:s', time() - $daysAgo * 86400 - random_int(0, 86399));

    $input = [
        'name'               => $prefix . $titles[array_rand($titles)] . ' #' . $i,
        'content'            => $contents[array_rand($contents)],
        'type'               => random_int(1, 2),
        'urgency'            => random_int(1, 5),
        'impact'             => random_int(1, 5),
        'priority'           => random_int(1, 5),
        'entities_id'        => $entities[array_rand($entities)],
        'itilcategories_id'  => $categories ? $categories[array_rand($categories)] : 0,
        'requesttypes_id'    => $requestTypes[array_rand($requestTypes)],
        'date'               => $date,
        '_users_id_requester' => $requesters[array_rand($requesters)],
    ];
    if ($status !== Ticket::INCOMING) {
        $input['_users_id_assign'] = $techs[array_rand($techs)];
    }

    $id = $ticket->add($input);
    if (!$id) {
        $failed++;
        fwrite(STDERR, "Falha ao criar ticket #$i\n");
        continue;
    }
    $created++;
    $ids[] = $id;

    $t = new Ticket();
    $t->getFromDB($id);

    // Followup em ~40% dos tickets atribuídos/encerrados
    if ($status !== Ticket::INCOMING && random_int(1, 100) <= 40) {
        (new ITILFollowup())->add([
            'itemtype' => 'Ticket',
            'items_id' => $id,
            'content'  => $followups[array_rand($followups)],
        ]);
    }

    if ($status === Ticket::SOLVED || $status === Ticket::CLOSED) {
        (new ITILSolution())->add([
            'itemtype' => 'Ticket',
            'items_id' => $id,
            'content'  => $solutions[array_rand($solutions)],
        ]);
        if ($status === Ticket::CLOSED) {
            $t->update(['id' => $id, 'status' => Ticket::CLOSED]);
        }
    }

    // Datas retroativas para dar realismo (date_creation/date_mod/solve/close)
    $created_ts = strtotime($date);
    $upd = ['date_creation' => $date, 'date_mod' => $date];
    if ($status === Ticket::SOLVED || $status === Ticket::CLOSED) {
        $solve = date('Y-m-d H:i:s', min(time(), $created_ts + random_int(3600, 5 * 86400)));
        $upd['solvedate'] = $solve;
        $upd['date_mod']  = $solve;
        if ($status === Ticket::CLOSED) {
            $upd['closedate'] = $solve;
        }
    }
    $DB->update('glpi_tickets', $upd, ['id' => $id]);
}

echo "Tickets criados: $created | falhas: $failed\n";
if ($ids) {
    echo 'IDs: ' . min($ids) . ' a ' . max($ids) . "\n";
}
