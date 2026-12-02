<?php

/**
 * Seeder de usuários (somente DEV).
 *
 * Uso (dentro do container):
 *   docker exec -u www-data glpi-web php /var/www/html/seeders/seed_users.php [quantidade] [--force]
 *
 * - Quantidade padrão: 50
 * - Login no formato "seed.<nome>.<sobrenome>.<n>"; e-mails em @example.com (fictícios).
 * - Senha de todos: Seed@12345
 * - Sem --force, aborta se já existirem usuários "seed.*".
 * - Notificações desativadas durante a execução.
 */

if (PHP_SAPI !== 'cli') {
    exit("Execute apenas via CLI.\n");
}

$total = 50;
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
$admin = new User();
$admin->getFromDB(2);
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $admin;
Session::init($auth);
Session::initEntityProfiles(2);
Session::changeProfile(array_key_first($_SESSION['glpiprofiles']));
Session::loadEntity(0, true);

$CFG_GLPI['use_notifications']     = 0;
$CFG_GLPI['notifications_mailing'] = 0;

$existing = countElementsInTable('glpi_users', ['name' => ['LIKE', 'seed.%']]);
if ($existing > 0 && !$force) {
    exit("Já existem $existing usuários seed.*. Use --force para criar mais.\n");
}

// ---- Dados de apoio ----
$profiles = [];
foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles']) as $p) {
    $profiles[$p['name']] = (int) $p['id'];
}
$entities = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_entities'])), 'id');

// Pool de perfis: maioria "Padrão" (requerentes), alguns técnicos e gerentes
$profilePool = array_merge(
    array_fill(0, 70, $profiles['Padrão'] ?? 0),
    array_fill(0, 20, $profiles['Técnico'] ?? 0),
    array_fill(0, 10, $profiles['Gerente'] ?? 0)
);

$firstNames = ['Ana', 'Bruno', 'Carla', 'Daniel', 'Eduarda', 'Felipe', 'Gabriela', 'Hugo', 'Isabela', 'João',
    'Karina', 'Lucas', 'Mariana', 'Nicolas', 'Olívia', 'Pedro', 'Rafaela', 'Samuel', 'Tatiana', 'Vinícius'];
$lastNames = ['Silva', 'Santos', 'Oliveira', 'Souza', 'Lima', 'Pereira', 'Costa', 'Ribeiro', 'Almeida', 'Carvalho',
    'Gomes', 'Martins', 'Rocha', 'Barbosa', 'Moreira', 'Cavalcante', 'Nogueira', 'Teixeira', 'Araújo', 'Mendes'];

$slug = static function (string $s): string {
    $s = iconv('UTF-8', 'ASCII//TRANSLIT', $s);
    return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $s));
};

$user    = new User();
$created = 0;
$failed  = 0;
$ids     = [];
$byProfile = [];
$run     = substr((string) time(), -5); // evita colisão de login entre execuções com --force

for ($i = 1; $i <= $total; $i++) {
    $first   = $firstNames[array_rand($firstNames)];
    $last    = $lastNames[array_rand($lastNames)];
    $login   = sprintf('seed.%s.%s.%s%d', $slug($first), $slug($last), $run, $i);
    $profile = $profilePool[array_rand($profilePool)];

    $input = [
        'name'          => $login,
        'password'      => 'Seed@12345',
        'password2'     => 'Seed@12345',
        'realname'      => $last,
        'firstname'     => $first,
        'is_active'     => 1,
        '_useremails'   => [$login . '@example.com'],
        '_entities_id'  => $entities[array_rand($entities)],
        '_is_recursive' => 0,
    ];
    if ($profile) {
        $input['_profiles_id'] = $profile;
    }

    $id = $user->add($input);
    if (!$id) {
        $failed++;
        fwrite(STDERR, "Falha ao criar usuário #$i ($login)\n");
        continue;
    }
    $created++;
    $ids[] = $id;
    $byProfile[$profile] = ($byProfile[$profile] ?? 0) + 1;
}

echo "Usuários criados: $created | falhas: $failed\n";
if ($ids) {
    echo 'IDs: ' . min($ids) . ' a ' . max($ids) . "\n";
}
echo 'Senha de todos: Seed@12345' . "\n";
