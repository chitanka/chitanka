<?php namespace App\Service\Sfb;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Temporary SFB work sessions under sfb-tmp. Nothing goes to DB.
 */
class SfbSessionStore {

	const SESSION_KEY = 'sfb_editor_id';

	private $tmpDir;
	private $ttl;

	public function __construct(string $sfbTmpDir, int $sfbSessionTtl = 86400) {
		$this->tmpDir = rtrim(str_replace('\\', '/', $sfbTmpDir), '/');
		$this->ttl = $sfbSessionTtl;
		if (!is_dir($this->tmpDir)) {
			@mkdir($this->tmpDir, 0775, true);
		}
	}

	public function getTmpDir(): string {
		return $this->tmpDir;
	}

	public function currentId(SessionInterface $session): ?string {
		$id = $session->get(self::SESSION_KEY);
		if (!$id || !is_dir($this->path($id))) {
			return null;
		}
		return $id;
	}

	public function create(SessionInterface $session, array $meta): string {
		$old = $this->currentId($session);
		if ($old) {
			$this->destroy($old);
		}
		$this->purgeExpired();

		$id = bin2hex(random_bytes(16));
		$dir = $this->path($id);
		@mkdir($dir . '/images', 0775, true);

		$meta = array_merge([
			'id' => $id,
			'createdAt' => time(),
			'updatedAt' => time(),
			'mode' => 'single',
			'kind' => 'txt',
			'fileName' => '',
			'formatted' => false,
			'infoApplied' => false,
			'smallBlock' => true,
			'findings' => [],
			'issues' => [],
			'imageFiles' => [],
		], $meta);

		$this->writeMeta($id, $meta);
		$this->writeText($id, '');
		$session->set(self::SESSION_KEY, $id);
		return $id;
	}

	public function destroyCurrent(SessionInterface $session): void {
		$id = $this->currentId($session);
		if ($id) {
			$this->destroy($id);
		}
		$session->remove(self::SESSION_KEY);
	}

	public function destroy(string $id): void {
		$dir = $this->path($id);
		if (!is_dir($dir)) {
			return;
		}
		$it = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($it as $file) {
			$file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
		}
		@rmdir($dir);
	}

	public function path(string $id, string $suffix = ''): string {
		$base = $this->tmpDir . '/' . preg_replace('/[^a-f0-9]/', '', $id);
		return $suffix === '' ? $base : $base . '/' . ltrim($suffix, '/');
	}

	public function readMeta(string $id): ?array {
		$file = $this->path($id, 'meta.json');
		if (!is_file($file)) {
			return null;
		}
		$data = json_decode(file_get_contents($file), true);
		return is_array($data) ? $data : null;
	}

	public function writeMeta(string $id, array $meta): void {
		$meta['updatedAt'] = time();
		$file = $this->path($id, 'meta.json');
		// Compact JSON — pretty-print with 900+ findings makes every apply crawl
		$json = json_encode($meta, JSON_UNESCAPED_UNICODE);
		if ($json === false) {
			// Invalid UTF-8 in hits/snippets used to wipe meta.json to empty → check shows 0
			$meta = $this->utf8CleanArray($meta);
			$json = json_encode($meta, JSON_UNESCAPED_UNICODE);
		}
		if ($json === false) {
			return; // never truncate an existing meta file to empty
		}
		file_put_contents($file, $json);
	}

	/** @param mixed $v */
	private function utf8CleanArray($v) {
		if (is_array($v)) {
			$out = [];
			foreach ($v as $k => $item) {
				$out[$k] = $this->utf8CleanArray($item);
			}
			return $out;
		}
		if (is_string($v)) {
			if (mb_check_encoding($v, 'UTF-8')) {
				return $v;
			}
			$fixed = @iconv('UTF-8', 'UTF-8//IGNORE', $v);
			return is_string($fixed) ? $fixed : preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v);
		}
		return $v;
	}

	public function updateMeta(string $id, array $patch): array {
		$meta = $this->readMeta($id) ?: [];
		$meta = array_merge($meta, $patch);
		$this->writeMeta($id, $meta);
		return $meta;
	}

	public function readText(string $id): string {
		$file = $this->path($id, 'text.sfb');
		return is_file($file) ? file_get_contents($file) : '';
	}

	public function writeText(string $id, string $text): void {
		// Normalize to LF in storage; download converts if needed
		$text = str_replace(["\r\n", "\r"], "\n", $text);
		file_put_contents($this->path($id, 'text.sfb'), $text);
		$this->touch($id);
	}

	public function readDocument(string $id): ?array {
		$file = $this->path($id, 'document.json');
		if (!is_file($file)) {
			return null;
		}
		$data = json_decode(file_get_contents($file), true);
		return is_array($data) ? $data : null;
	}

	public function writeDocument(string $id, array $document): void {
		$json = json_encode($document, JSON_UNESCAPED_UNICODE);
		if ($json === false) {
			$document = $this->utf8CleanArray($document);
			$json = json_encode($document, JSON_UNESCAPED_UNICODE);
		}
		if ($json === false) {
			return;
		}
		file_put_contents($this->path($id, 'document.json'), $json);
		$this->touch($id);
	}

	public function imagesDir(string $id): string {
		$dir = $this->path($id, 'images');
		if (!is_dir($dir)) {
			@mkdir($dir, 0775, true);
		}
		return $dir;
	}

	public function touch(string $id): void {
		$meta = $this->readMeta($id);
		if ($meta) {
			$meta['updatedAt'] = time();
			$this->writeMeta($id, $meta);
		}
	}

	public function purgeExpired(): void {
		$now = time();
		foreach (glob($this->tmpDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
			$metaFile = $dir . '/meta.json';
			$mtime = is_file($metaFile) ? filemtime($metaFile) : filemtime($dir);
			if ($mtime && ($now - $mtime) > $this->ttl) {
				$id = basename($dir);
				$this->destroy($id);
			}
		}
	}

	/**
	 * UTF-8 without BOM bytes for download.
	 */
	public function textBytesNoBom(string $id): string {
		$text = $this->readText($id);
		if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) {
			$text = substr($text, 3);
		}
		return $text;
	}
}
