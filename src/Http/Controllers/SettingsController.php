<?php

namespace KeyAgency\KaiPersonalize\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use KeyAgency\KaiPersonalize\Commands\CleanupFingerprints;
use KeyAgency\KaiPersonalize\Commands\CleanupVisitorData;
use KeyAgency\KaiPersonalize\Commands\RefreshApiCache;
use KeyAgency\KaiPersonalize\Edition;
use KeyAgency\KaiPersonalize\ServiceProvider;
use Statamic\Http\Controllers\CP\CpController;

class SettingsController extends CpController
{
    /**
     * The commands the Tools tab may run.
     *
     * A fixed map, keyed on a short slug: the browser sends the slug and never a
     * command string, so there is no path from the request to Artisan beyond
     * these three entries. Arguments are part of the definition for the same
     * reason — a --days or --apply coming from the client would be a way to run
     * something nobody intended.
     */
    protected const TOOLS = [
        'cleanup-fingerprints' => [
            'command' => 'kai:cleanup-fingerprints',
            'class' => CleanupFingerprints::class,
            'arguments' => ['--apply' => true],
            'destructive' => true,
        ],
        'refresh-cache' => [
            'command' => 'kai:refresh-cache',
            'class' => RefreshApiCache::class,
            'arguments' => ['--all' => true],
            'destructive' => false,
        ],
        'cleanup-visitors' => [
            'command' => 'kai:cleanup',
            'class' => CleanupVisitorData::class,
            // --force because the command asks for confirmation otherwise, and
            // there is no console to answer it from: the request would hang.
            'arguments' => ['--days' => 30, '--force' => true],
            'destructive' => true,
        ],
    ];

    public function index()
    {
        return view('kai-personalize::settings.index', [
            'title' => __('kai-personalize::messages.settings.title'),
            'config' => config('kai-personalize'),
            'version' => ServiceProvider::version(),
            'edition' => Edition::get(),
            'toolCommands' => $this->toolCommands(),
        ]);
    }

    /**
     * The command line each tool actually runs, derived from the same map that
     * runs it. Typing them out in the template would let the two drift apart.
     *
     * @return array<string, string>
     */
    protected function toolCommands(): array
    {
        return collect(self::TOOLS)->map(function (array $tool) {
            $line = 'php please '.$tool['command'];

            foreach ($tool['arguments'] as $name => $value) {
                $line .= $value === true ? ' '.$name : ' '.$name.'='.$value;
            }

            return $line;
        })->all();
    }

    public function update(Request $request)
    {
        // For now, just flash a success message
        // Full implementation would save to config file
        return back()->with('success', __('kai-personalize::messages.settings.saved'));
    }

    /**
     * Run one of the whitelisted maintenance commands and return its output.
     */
    public function runTool(Request $request)
    {
        abort_unless($request->user()?->can('manage kai-personalize settings'), 403);

        $tool = self::TOOLS[$request->input('tool')] ?? null;

        if (! $tool) {
            return response()->json([
                'message' => __('kai-personalize::messages.settings.tools.unknown'),
            ], 422);
        }

        // Deleting a few thousand visitors takes longer than a default web
        // request is allowed to; this runs from the CP by hand, not on a hot path.
        @set_time_limit(300);

        $started = microtime(true);

        try {
            // Statamic registers addon commands only when running in the
            // console, so the name alone does not resolve here. Registering the
            // instance first is what makes Artisan::call() find it.
            Artisan::registerCommand(app($tool['class']));

            $exitCode = Artisan::call($tool['command'], $tool['arguments']);
            $output = trim(Artisan::output());
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'output' => $e->getMessage(),
                'duration' => round((microtime(true) - $started) * 1000),
            ], 500);
        }

        return response()->json([
            'success' => $exitCode === 0,
            'output' => $output !== '' ? $output : __('kai-personalize::messages.settings.tools.no_output'),
            'duration' => round((microtime(true) - $started) * 1000),
        ]);
    }
}
