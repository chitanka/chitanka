<?php namespace App\Service\Sfb;

use App\Persistence\CategoryRepository;

/**
 * Languages / work types / labels from MyLibNomenclatures.ini;
 * categories always from the live `category` table (same source as the site).
 */
class NomenclatureLoader {

	private $iniPath;
	private $categories;
	private $cache;

	public function __construct(string $sfbNomenclaturesIni, CategoryRepository $categories) {
		$this->iniPath = $sfbNomenclaturesIni;
		$this->categories = $categories;
	}

	public function all(): array {
		if ($this->cache !== null) {
			return $this->cache;
		}
		$sections = $this->parseIni();
		$this->cache = [
			'languages' => $this->pairs($sections['Languages'] ?? []),
			'workTypes' => $this->pairs($sections['WorkTypes'] ?? []),
			'bookTypes' => $this->pairs($sections['BookTypes'] ?? []),
			'categories' => $this->categoriesFromDb(),
			'labels' => $this->items($sections['Labels'] ?? []),
		];
		return $this->cache;
	}

	/** @return array<int, array{code:string,label:string}> */
	private function categoriesFromDb(): array {
		$out = [];
		foreach ($this->categories->getAll() as $row) {
			$code = (string) ($row['slug'] ?? '');
			$label = (string) ($row['name'] ?? '');
			if ($code === '' || $label === '') {
				continue;
			}
			$out[] = ['code' => $code, 'label' => $label];
		}
		return $out;
	}

	private function pairs(array $map): array {
		$out = [];
		foreach ($map as $code => $label) {
			$out[] = [$code, $label];
		}
		return $out;
	}

	private function items(array $map): array {
		$out = [];
		foreach ($map as $code => $label) {
			$out[] = ['code' => $code, 'label' => $label];
		}
		return $out;
	}

	private function parseIni(): array {
		if (!is_file($this->iniPath)) {
			return [];
		}
		$raw = file_get_contents($this->iniPath);
		if ($raw === false) {
			return [];
		}
		// Strip UTF-8 BOM if present
		if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
			$raw = substr($raw, 3);
		}
		$sections = [];
		$current = null;
		foreach (preg_split("/\r\n|\n|\r/", $raw) as $line) {
			$line = trim($line);
			if ($line === '' || $line[0] === ';' || $line[0] === '#') {
				continue;
			}
			if (preg_match('/^\[(.+)\]$/', $line, $m)) {
				$current = $m[1];
				$sections[$current] = [];
				continue;
			}
			if ($current === null) {
				continue;
			}
			$pos = strpos($line, '=');
			if ($pos === false) {
				continue;
			}
			$code = trim(substr($line, 0, $pos));
			$label = trim(substr($line, $pos + 1));
			if ($code !== '') {
				$sections[$current][$code] = $label;
			}
		}
		return $sections;
	}
}
