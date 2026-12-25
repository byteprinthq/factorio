<?php

declare(strict_types=1);

namespace Factorio;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Pterodactyl\Enum\JwtScope;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Nodes\NodeJwt;

/** Files between the browser and the node, as the file manager of the panel does it: with an address that is good for a quarter of an hour. */
trait Hands
{
    private function download(Request $request, Server $server, string $path): string
    {
        Activity::event('server:file.download')->subject($server)->property('file', $path)->log();

        return $server->node->getConnectionAddress().'/download/file?token='.$this->token($request, $server, JwtScope::FileDownload, ['file_path' => $path]);
    }

    /** @return array{url: string, folder: string} */
    private function uploading(Request $request, Server $server): array
    {
        $files = new ServerFiles($server);
        $files->folder(Saves::ARRIVALS);
        // What was sent here a day ago and never taken in.
        $old = array_filter($files->in(Saves::ARRIVALS), fn (array $entry): bool => strtotime($entry['changed']) < time() - 86_400);
        $old === [] || $files->remove(...array_map(fn (int|string $name): string => Saves::ARRIVALS."/$name", array_keys($old)));

        return ['url' => $server->node->getConnectionAddress().'/upload/file?token='.$this->token($request, $server, JwtScope::FileUpload, []), 'folder' => Saves::ARRIVALS];
    }

    /** @param array<string, string> $claims */
    private function token(Request $request, Server $server, JwtScope $scope, array $claims): string
    {
        $user = $request->user();

        return app(NodeJwt::class)->issue($server->node, $scope, identifiedBy: $user->id.$server->uuid, expiresAt: CarbonImmutable::now()->addMinutes(15), user: $user, claims: $claims + ['server_uuid' => $server->uuid])->toString();
    }
}
