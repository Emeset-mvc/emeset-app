<?php

namespace App\Commands;

use Emeset\Contracts\Cli\Output;
use Emeset\Contracts\Cli\Parser;
use FastRoute\BadRouteException;
use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use PhpToken;
use ReflectionClass;
use RuntimeException;

class Scaffold
{
    public function page(Parser $args, Output $output): void
    {
        $name = $this->className($args->getArgs()["name"], $output);
        $view = strtolower($name) . ".php";
        $appDir = dirname(__DIR__);
        $controllerPath = "$appDir/Controllers/$name.php";
        $viewPath = "$appDir/Views/$view";

        $controller = <<<PHP
            <?php

            namespace App\Controllers;

            use Emeset\Contracts\Container;
            use Emeset\Contracts\Http\Request;
            use Emeset\Contracts\Http\Response;

            class $name
            {
                public function index(Request \$request, Response \$response, Container \$container): Response
                {
                    \$response->setTemplate("$view");
                    return \$response;
                }
            }

            PHP;
        $template = <<<HTML
            <!doctype html>
            <html lang="ca">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <link rel="stylesheet" href="/main.css">
              <title>$name</title>
            </head>
            <body>
              <main class="page">
                <h1 class="page-title">$name</h1>
              </main>
            </body>
            </html>

            HTML;

        if (!$this->writeNewFile($controllerPath, $controller)) {
            $this->fail($output, "No s'ha pogut crear App/Controllers/$name.php.");
        }

        if (!$this->writeNewFile($viewPath, $template)) {
            unlink($controllerPath);
            $this->fail($output, "No s'ha pogut crear App/Views/$view.");
        }

        $output->success("Creats App/Controllers/$name.php i App/Views/$view.");
    }

    public function model(Parser $args, Output $output): void
    {
        $name = $this->className($args->getArgs()["name"], $output);
        $directory = dirname(__DIR__) . "/Models";

        if (!is_dir($directory) && !@mkdir($directory) && !is_dir($directory)) {
            $this->fail($output, "No s'ha pogut crear App/Models.");
        }

        $model = <<<PHP
            <?php

            namespace App\Models;

            class $name
            {
            }

            PHP;

        if (!$this->writeNewFile("$directory/$name.php", $model)) {
            $this->fail($output, "No s'ha pogut crear App/Models/$name.php.");
        }

        $output->success("Creat App/Models/$name.php.");
    }

    public function route(Parser $args, Output $output): void
    {
        $name = $this->className($args->getOpt("controller"), $output);
        $method = $args->getOpt("method");
        $controller = "App\\Controllers\\$name";
        if (!class_exists($controller)) {
            $this->fail($output, "El controlador $name no existeix.");
        }

        $class = new ReflectionClass($controller);
        if (!$class->hasMethod($method) || !$class->getMethod($method)->isPublic()) {
            $this->fail($output, "El controlador $name no té cap mètode públic anomenat $method.");
        }

        $path = "/" . trim($args->getArgs()["path"], "/");
        $line = sprintf(
            '$app->get(%s, [\\%s::class, %s]);',
            var_export($path, true),
            $controller,
            var_export($class->getMethod($method)->getName(), true)
        );

        try {
            $this->appendRoute($path, $line);
        } catch (RuntimeException | BadRouteException | \ParseError $error) {
            $this->fail($output, $error->getMessage());
        }

        $output->success("Afegida la ruta GET $path a App/routes.php.");
    }

    private function appendRoute(string $path, string $line): void
    {
        $file = @fopen(dirname(__DIR__) . "/routes.php", "r+b");
        if ($file === false) {
            throw new RuntimeException("No s'ha pogut obrir App/routes.php per escriure-hi.");
        }

        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException("No s'ha pogut blocar App/routes.php.");
            }

            $source = stream_get_contents($file);
            if ($source === false) {
                throw new RuntimeException("No s'ha pogut llegir App/routes.php.");
            }

            $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
            if (!array_any($tokens, static fn (PhpToken $token): bool => $token->is(T_OPEN_TAG))) {
                throw new RuntimeException("App/routes.php ha de contenir codi PHP.");
            }

            $routes = new RouteCollector(new Std(), new GroupCountBased());
            foreach ($this->getPaths($tokens) as $existingPath) {
                $routes->addRoute("GET", $existingPath, true);
            }
            $routes->addRoute("GET", $path, true);

            $newline = str_contains($source, "\r\n") ? "\r\n" : "\n";
            $tail = $tokens[array_key_last($tokens)];
            $prefix = $tail->is([T_CLOSE_TAG, T_INLINE_HTML]) ? "<?php" : $newline;
            $addition = $prefix . $newline . $line . $newline;
            PhpToken::tokenize($source . $addition, TOKEN_PARSE);

            if (fwrite($file, $addition) !== strlen($addition) || !fflush($file)) {
                ftruncate($file, strlen($source));
                throw new RuntimeException("No s'ha pogut afegir la ruta a App/routes.php.");
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @param list<PhpToken> $tokens
     * @return list<string>
     */
    private function getPaths(array $tokens): array
    {
        $tokens = array_values(array_filter($tokens, static fn (PhpToken $token): bool => !$token->isIgnorable()));
        $paths = [];
        for ($i = 0; isset($tokens[$i + 5]); $i++) {
            if (!$tokens[$i]->is(T_VARIABLE) || $tokens[$i]->text !== '$app'
                || !$tokens[$i + 1]->is(T_OBJECT_OPERATOR)
                || !in_array(strtolower($tokens[$i + 2]->text), ["get", "route"], true)
                || !$tokens[$i + 3]->is("(")
                || !$tokens[$i + 4]->is(T_CONSTANT_ENCAPSED_STRING)
                || !$tokens[$i + 5]->is(",")
            ) {
                continue;
            }

            $literal = $tokens[$i + 4]->text;
            $value = strtr(substr($literal, 1, -1), ["\\\\" => "\\", "\\" . $literal[0] => $literal[0]]);
            $paths[] = "/" . ltrim($value, "/");
        }

        return $paths;
    }

    private function className(string $name, Output $output): string
    {
        $reservedNames = [
            "bool", "false", "float", "int", "iterable", "mixed", "never",
            "null", "object", "parent", "self", "string", "true", "void",
        ];
        if (!preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $name)
            || in_array(strtolower($name), $reservedNames, true)
        ) {
            $this->fail($output, "El nom ha de ser un identificador de classe PHP.");
        }

        try {
            token_get_all("<?php class $name {}", TOKEN_PARSE);
        } catch (\ParseError) {
            $this->fail($output, "El nom ha de ser un identificador de classe PHP.");
        }

        return $name;
    }

    private function writeNewFile(string $path, string $contents): bool
    {
        $file = @fopen($path, "xb");
        if ($file === false) {
            return false;
        }

        $bytes = fwrite($file, $contents);
        $closed = fclose($file);
        if ($bytes === strlen($contents) && $closed) {
            return true;
        }

        unlink($path);
        return false;
    }

    private function fail(Output $output, string $message): never
    {
        $output->error($message);
        exit(1);
    }
}
