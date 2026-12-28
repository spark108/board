<?php
declare(strict_types=1);

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new \Symfony\Bundle\FrameworkBundle\FrameworkBundle();
        yield new \Symfony\Bundle\TwigBundle\TwigBundle();
    }

    public function getCacheDir(): string { return $this->getProjectDir().'/data/cache/v6'; }
    public function getLogDir(): string { return $this->getProjectDir().'/data/log'; }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('twig', [
            'default_path' => '%kernel.project_dir%/template',
            'strict_variables' => true,
        ]);
        $container->extension('framework', [
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'router' => ['utf8' => true],
            'http_client' => [],
            'session' => [
                'name' => 'DOSKASESSID',
                'cookie_secure' => 'auto',
                'cookie_samesite' => 'lax',
                'cookie_httponly' => true,
            ],
        ]);
        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(Web::class)->tag('controller.service_arguments');
        $services->set(ArchiveController::class)->tag('controller.service_arguments');
        $services->set(BoardImport::class);
        $services->set(BoardExport::class);
        $services->set(Guard::class);
        $services->set(Database::class);
        $services->set(Boards::class);
        $services->set(Telegram::class)->arg('$clientId', '%env(TELEGRAM_CLIENT_ID)%');
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__.'/Web.php', 'attribute');
        $routes->import(__DIR__.'/ArchiveController.php', 'attribute');
    }
}
