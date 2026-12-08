<?php

declare(strict_types=1);

use App\Database\AdminSeeder;
use App\Utils\Config;
use App\Utils\Database;
use App\Utils\Env;
use App\Utils\Logger;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be executed from the command line.\n");
    exit(1);
}

$basePath = dirname(__DIR__, 2);
require $basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

$options = getopt('', ['name::', 'email::', 'password::', 'allow-additional']);
if ($options === false) {
    $options = [];
}

/**
 * Prompt the operator cleanly when a CLI option or env variable is not provided.
 */
function readCliPrompt(string $label): string
{
    echo $label;
    $line = fgets(STDIN);
    return $line === false ? '' : trim($line);
}

try {
    Env::load($basePath);
    Config::load($basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php');

    $logger = new Logger(
        $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log'
    );
    $pdo = Database::getConnection($logger);
    $seeder = new AdminSeeder($pdo);

    $allowAdditional = array_key_exists('allow-additional', $options);
    if (!$allowAdditional && $seeder->adminExists()) {
        echo "An active Admin account already exists. Skipping duplicate Admin creation.\n";
        echo "Pass --allow-additional if you intentionally want to provision another Admin account.\n";
        exit(0);
    }

    $name = isset($options['name']) ? (string) $options['name'] : (string) (Env::get('ADMIN_SEED_NAME') ?? '');
    $email = isset($options['email']) ? (string) $options['email'] : (string) (Env::get('ADMIN_SEED_EMAIL') ?? '');
    $password = isset($options['password']) ? (string) $options['password'] : (string) (Env::get('ADMIN_SEED_PASSWORD') ?? '');

    if (trim($name) === '') {
        $name = readCliPrompt('Admin full name: ');
    }
    if (trim($email) === '') {
        $email = readCliPrompt('Admin email: ');
    }
    if (trim($password) === '') {
        $password = readCliPrompt('Admin password (min 8 chars, input will not be logged): ');
    }

    $result = $seeder->seed($name, $email, $password);
    if ($result['status'] === 'skipped') {
        echo sprintf(
            "Skipped Admin provisioning: user with email '%s' already exists (id=%d).\n",
            $result['email'],
            (int) $result['id']
        );
        exit(0);
    }

    echo sprintf(
        "Provisioned Admin account: id=%d, email=%s\n",
        (int) $result['id'],
        $result['email']
    );
    exit(0);
} catch (Throwable $exception) {
    fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . "\n");
    exit(1);
} finally {
    Database::disconnect();
}
