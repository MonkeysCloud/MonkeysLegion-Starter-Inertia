<?php

declare(strict_types=1);

namespace Tests\Performance\Benchmarks;

use MonkeysLegion\Template\Compiler;
use MonkeysLegion\Template\Loader;
use MonkeysLegion\Template\Parser;
use MonkeysLegion\Template\Renderer;

/**
 * Benchmark template rendering performance.
 */
final class TemplateBench
{
    private Renderer $renderer;
    private ?string $cacheDir = null;

    public function __construct()
    {
        // Create a renderer with compiled templates
        $cacheDir = sys_get_temp_dir() . '/ml-bench-templates-' . uniqid();
        if (!mkdir($cacheDir, 0700)) {
            throw new \RuntimeException('Could not create benchmark template cache');
        }
        $this->cacheDir = $cacheDir;
        $parser = new Parser();
        $this->renderer = new Renderer(
            parser: $parser,
            compiler: new Compiler($parser),
            loader: new Loader(__DIR__ . '/templates', $cacheDir),
            cacheDir: $cacheDir,
        );
    }

    public function __destruct()
    {
        if (isset($this->cacheDir)) {
            $files = new \FilesystemIterator($this->cacheDir);
            foreach ($files as $file) {
                unlink($files->getPathname());
            }
            rmdir($this->cacheDir);
        }
    }

    /**
     * @Revs(100)
     * @Iterations(10)
     * @Warmup(2)
     */
    public function benchRender10Vars(): void
    {
        $data = [];
        for ($i = 0; $i < 10; $i++) {
            $data["var{$i}"] = "value{$i}";
        }
        $this->renderer->render('simple', ['values' => $data]);
    }

    /**
     * @Revs(50)
     * @Iterations(5)
     * @Warmup(1)
     */
    public function benchRender100Vars(): void
    {
        $data = [];
        for ($i = 0; $i < 100; $i++) {
            $data["var{$i}"] = "value{$i}";
        }
        $this->renderer->render('simple', ['values' => $data]);
    }

    /**
     * @Revs(20)
     * @Iterations(5)
     * @Warmup(1)
     */
    public function benchRenderLoop1000(): void
    {
        $items = array_map(fn ($i) => ['id' => $i, 'name' => "Item {$i}"], range(1, 1000));
        $this->renderer->render('loop', ['items' => $items]);
    }
}
