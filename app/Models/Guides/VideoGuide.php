<?php

namespace App\Models\Guides;

use App\Support\Options;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One how-to video (Admin › Video guides). topic is a value of config/options.php video_guide_topics; that option's
 * meta.portals says which portals list it. video_url is a YouTube, Vimeo or Loom link, or a direct .mp4 / .webm file.
 */
class VideoGuide extends Model
{
    public const LANGUAGES = ['en' => 'English', 'sw' => 'Kiswahili'];

    protected $table = 'video_guides';

    protected $guarded = ['id'];

    protected $casts = [
        'is_published' => 'boolean',
        'published_at' => 'datetime',
        'duration_seconds' => 'integer',
        'sort_order' => 'integer',
    ];

    /** The topics of a portal, in the order the list gives them. */
    public static function topicsFor(string $portal): array
    {
        return array_values(array_map(
            fn ($o) => $o['value'],
            array_filter(Options::list('video_guide_topics'), fn ($o) => in_array($portal, $o['meta']['portals'] ?? [], true)),
        ));
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }

    /** Published videos in the order the page shows them: by section order, then sort_order, newest first. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderByDesc('published_at')->orderByDesc('id');
    }

    /** "youtube", "vimeo", "loom", "file", or null when the link cannot be played on the page. */
    public static function providerOf(?string $url): ?string
    {
        $parts = parse_url((string) $url);
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) return null;
        $host = preg_replace('/^(www\.|m\.)/', '', strtolower($parts['host'] ?? ''));
        $path = $parts['path'] ?? '';

        return match (true) {
            in_array($host, ['youtube.com', 'youtu.be'], true) => 'youtube',
            in_array($host, ['vimeo.com', 'player.vimeo.com'], true) => 'vimeo',
            $host === 'loom.com' && preg_match('#^/(share|embed)/[a-f0-9]{16,}#i', $path) => 'loom',
            (bool) preg_match('/\.(mp4|webm|ogg|mov)$/i', $path) => 'file',
            default => null,
        };
    }

    /** The picture of a YouTube video when no thumbnail was given. */
    public function thumbnail(): ?string
    {
        if ($this->thumbnail_url) return $this->thumbnail_url;
        if (self::providerOf($this->video_url) !== 'youtube') return null;
        $parts = parse_url($this->video_url);
        parse_str($parts['query'] ?? '', $query);
        $path = trim($parts['path'] ?? '', '/');
        $id = $query['v'] ?? (preg_match('#^(embed|shorts|live)/([\w-]+)#', $path, $m) ? $m[2] : ($path ?: null));

        return $id && preg_match('/^[\w-]{6,}$/', $id) ? "https://i.ytimg.com/vi/{$id}/hqdefault.jpg" : null;
    }

    public function toClient(): array
    {
        return [
            'id' => $this->id,
            'topic' => $this->topic,
            'title' => $this->title,
            'description' => $this->description,
            'video_url' => $this->video_url,
            'provider' => self::providerOf($this->video_url),
            'thumbnail_url' => $this->thumbnail(),
            'duration_seconds' => $this->duration_seconds,
            'language' => $this->language,
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}
