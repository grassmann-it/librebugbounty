<?php

namespace App;

use App\Service\CodeGeneration;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    private ?string $generationBuildDir = null;

    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    /**
     * Without debug, Symfony never checks whether a compiled container is still fresh. The supervised
     * report worker runs the dev environment with APP_DEBUG=0, so its build directory is keyed by the
     * code generation (commit, migrations, dependencies): after a deploy it compiles a new container
     * instead of booting the new code against the previous one. `cache:clear` still removes these.
     */
    public function getBuildDir(): string
    {
        if ($this->debug || $this->environment !== 'dev') {
            return parent::getBuildDir();
        }

        return $this->generationBuildDir ??= parent::getBuildDir().'/nodebug-'
            .substr((new CodeGeneration($this->getProjectDir()))->current(), 0, 16);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->import($this->getProjectDir().'/config/{packages}/*.yaml');
        $container->import($this->getProjectDir().'/config/{packages}/'.$this->environment.'/*.yaml');

        if (is_file($this->getProjectDir().'/config/services.yaml')) {
            $container->import($this->getProjectDir().'/config/services.yaml');
            $servicesFile = $this->getProjectDir().'/config/services_'.$this->environment.'.yaml';
            if (is_file($servicesFile)) {
                $container->import($servicesFile);
            }
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import($this->getProjectDir().'/config/routes.yaml');
    }
}
