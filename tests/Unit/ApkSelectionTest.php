<?php

namespace Tests\Unit;

use App\Http\Controllers\AppDownloadController;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// No application bootstrap, environment, database, or shared release directory.
final class ApkSelectionTest extends TestCase
{
    public function test_head_and_get_select_only_verified_variants_of_latest_universal(): void
    {
        $previous = Container::getInstance();
        $container = new Container();
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'apk-'.bin2hex(random_bytes(10));
        mkdir($root);
        try {
            Container::setInstance($container);
            $container->instance('config', new Repository(['app_download' => ['dir' => $root]]));
            $factory = $this->createMock(ResponseFactory::class);
            $factory->method('download')->willReturnCallback(static function ($path, $name, $headers) {
                return (new BinaryFileResponse($path, 200, $headers))->setContentDisposition('attachment', $name);
            });
            $container->instance(ResponseFactory::class, $factory);
            $file = 'pkgenerus-1.5.3-20.apk';
            file_put_contents("$root/$file", 'universal');
            file_put_contents("$root/pkgenerus-1.5.2-19.apk", 'old');
            file_put_contents("$root/pkgenerus-arm64-v8a-1.6.0-30.apk", 'stray');
            $controller = new AppDownloadController();
            $check = function ($query, $expected) use ($controller, $file) {
                foreach (['HEAD', 'GET'] as $method) {
                    $request = Request::create('/download_app/apk'.$query, $method);
                    $response = $controller->apk($request)->prepare($request);
                    self::assertSame($expected, $response->headers->get('X-Apk-Abi'));
                    self::assertSame(hash('sha256', $expected), $response->headers->get('X-Apk-Sha256'));
                    self::assertSame((string) strlen($expected), $response->headers->get('Content-Length'));
                    self::assertStringContainsString($file, $response->headers->get('Content-Disposition'));
                    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
                    self::assertSame($expected, file_get_contents($response->getFile()->getPathname()));
                }
            };
            foreach (['arm64-v8a', 'armeabi-v7a'] as $abi) {
                mkdir("$root/$abi");
                $path = "$root/$abi/$file";
                file_put_contents("$root/$abi/pkgenerus-1.5.2-19.apk", 'old');
                $check("?abi=$abi", 'universal');
                file_put_contents($path, $abi);
                file_put_contents($path.'.sha256', 'invalid');
                $check("?abi=$abi", 'universal');
                file_put_contents($path.'.sha256', hash('sha256', $abi));
                clearstatcache();
                $check("?abi=$abi", $abi);
            }
            foreach (['', '?abi[]=arm64-v8a', '?abi=x86_64', '?abi=..%2Farm64-v8a', '?abi=unknown'] as $query) {
                $check($query, 'universal');
            }
        } finally {
            Container::setInstance($previous);
            (new Filesystem())->deleteDirectory($root);
        }
    }
}
