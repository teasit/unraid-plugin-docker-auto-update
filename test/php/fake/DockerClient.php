<?php
// Fake of Unraid's dynamix.docker.manager/include/DockerClient.php: answers from
// /tmp/dau-test/docker.json. Like the real file it relies on globals, so the test also proves that
// check.php includes it at file scope.
file_put_contents('/tmp/dau-test/loaded', "DockerClient.php\n", FILE_APPEND);
// Like the real file (through Translations.php), clear globals that check.php might want to use.
unset($return, $jscript, $root, $help, $store, $uri, $more, $text);
$config = $client = $updater = $state = $lock = $name = $entry = null;
$dauFake = json_decode(file_get_contents('/tmp/dau-test/docker.json'), true);
$dockerManPaths = ['update-status' => '/tmp/dau-test/status.json'];

class DockerClient
{
    public function getDockerContainers()
    {
        global $dauFake;
        return $dauFake['containers'];
    }

    public function getImageID($image)
    {
        global $dauFake;
        return $dauFake['images'][$image] ?? null;
    }
}

class DockerUpdate
{
    public function getRemoteVersionV2($image)
    {
        global $dauFake;
        return $dauFake['remote'][$image] ?? null;
    }

    public function inspectLocalVersion($image)
    {
        global $dauFake;
        return $dauFake['local'][$image] ?? null;
    }

    public function getUpdateStatus($image)
    {
        global $dockerManPaths;
        $status = json_decode((string) @file_get_contents($dockerManPaths['update-status']), true) ?: [];
        return isset($status[$image]) ? $status[$image]['status'] === 'true' : null;
    }

    public function setUpdateStatus($image, $version)
    {
        global $dockerManPaths;
        $status = json_decode((string) @file_get_contents($dockerManPaths['update-status']), true) ?: [];
        $status[$image] = ['local' => $version, 'remote' => $version, 'status' => 'true'];
        file_put_contents($dockerManPaths['update-status'], json_encode($status, JSON_UNESCAPED_SLASHES)); // as Unraid's saveJSON
    }
}
