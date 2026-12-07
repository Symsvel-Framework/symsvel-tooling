<?php

declare(strict_types=1);

namespace SymSvel\Tooling\Update;

/**
 * Applies workspace-wide native plans inside a transaction owned by WorkspaceUpdater.
 * No snapshots, Composer calls or cleanup belong to this class.
 */
final class WorkspaceNativeApply
{
    public function __construct(private readonly ComponentNativeFileApplier $applier = new ComponentNativeFileApplier())
    {
    }

    /**
     * @param array<string, array{revision: string, incoming: array<string, string>, baseline: array<string, string>, plan: array{add: list<string>, replace: list<string>, delete: list<string>, conflicts: list<string>}, upstream: string}> $prepared
     */
    public function apply(string $backend, array $prepared): void
    {
        $manifest = new ComponentManifest($backend);
        foreach ($prepared as $component => $entry) {
            if (!in_array($component, ['bo', 'app', 'front'], true)) {
                throw WorkspaceDiagnostic::argument('unknown_component', ['%component%'=>$component]);
            }
            if ($entry['plan']['conflicts'] !== []) {
                throw WorkspaceDiagnostic::error('native_plan_invalid', ['%component%'=>$component]);
            }
        }
        // Revalidate every target across every component before the first write.
        // This catches local edits made after the workspace-wide preflight.
        foreach ($prepared as $component => $entry) {
            $directory = dirname($backend).'/'.$component;
            if (is_link($directory) || !is_dir($directory)) {
                throw WorkspaceDiagnostic::error('component_missing', ['%component%'=>$component]);
            }
            foreach (['add', 'replace', 'delete'] as $action) {
                foreach ($entry['plan'][$action] as $path) {
                    if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\')
                        || in_array('.', explode('/', $path), true) || in_array('..', explode('/', $path), true)
                        || in_array('', explode('/', $path), true)) {
                        throw WorkspaceDiagnostic::error('native_path_invalid', ['%path%'=>$component.'/'.$path]);
                    }
                    if ($action !== 'delete') {
                        $source = $entry['upstream'].'/'.$path;
                        $sourceParent = dirname($source);
                        while ($sourceParent !== $entry['upstream']) {
                            if (is_link($sourceParent) || !str_starts_with($sourceParent, $entry['upstream'].'/')) {
                                throw WorkspaceDiagnostic::error('upstream_path_untrusted', ['%path%'=>$component.'/'.$path]);
                            }
                            $sourceParent = dirname($sourceParent);
                        }
                        $expected = $entry['incoming'][$path] ?? null;
                        if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)
                            || !is_file($source) || is_link($source)
                            || hash_file('sha256', $source) !== $expected) {
                            throw WorkspaceDiagnostic::error('native_source_changed', ['%path%'=>$component.'/'.$path]);
                        }
                    }
                    $target = $directory.'/'.$path;
                    $parent = dirname($target);
                    while ($parent !== $directory) {
                        if (is_link($parent) || is_file($parent) || !str_starts_with($parent, $directory.'/')) {
                            throw WorkspaceDiagnostic::error('native_path_untrusted', ['%path%'=>$component.'/'.$path]);
                        }
                        $parent = dirname($parent);
                    }
                    if ($action === 'add') {
                        if (file_exists($target) || is_link($target)) {
                            throw WorkspaceDiagnostic::error('concurrent_addition', ['%path%'=>$component.'/'.$path]);
                        }
                    } elseif (!isset($entry['baseline'][$path]) || !is_file($target) || is_link($target)
                        || hash_file('sha256', $target) !== $entry['baseline'][$path]) {
                        throw WorkspaceDiagnostic::error('concurrent_modification', ['%path%'=>$component.'/'.$path]);
                    }
                }
            }
        }
        foreach ($prepared as $component => $entry) {
            $directory = dirname($backend).'/'.$component;
            $this->applier->apply($directory, $entry['upstream'], $entry['plan'], $entry['baseline']);
        }
        // Commit provenance only after all native file applications succeed.
        // The caller must restore sources and manifest if this stage fails.
        foreach ($prepared as $component => $entry) {
            $manifest->set($component, $entry['revision'], $entry['incoming']);
        }
    }
}
