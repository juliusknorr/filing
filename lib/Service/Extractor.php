<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Filing\Service;

use OCP\Files\File;

final class Extractor {
	private const LIMIT = 10485760;
	// Only the first pages are read, and the tools do not load the whole file.
	private const PDF_LIMIT = 52428800;
	private const PAGES = 6;
	private const LENGTH = 65536;

	/** Text of the first pages. It is complete if no page was left out and each of them has text. */
	public function read(File $file, bool $thumbnail = false): ?array {
		$pdf = $file->getMimeType() === 'application/pdf';
		$limit = $pdf ? self::PDF_LIMIT : self::LIMIT;
		if (!$file->isReadable() || $file->getSize() < 1 || $file->getSize() > $limit
			|| !in_array($file->getMimeType(), ['application/pdf', 'image/jpeg', 'image/png'], true)) {
			return null;
		}
		$dir = sys_get_temp_dir() . '/filing-' . bin2hex(random_bytes(16));
		if (!mkdir($dir, 0700)) {
			return null;
		}
		try {
			$input = $file->fopen('r');
			$output = fopen("$dir/input", 'w');
			if (!$input || !$output) {
				return null;
			}
			try {
				$copied = stream_copy_to_stream($input, $output, $limit + 1);
			} finally {
				fclose($input);
			}
			if (!fclose($output) || $copied !== $file->getSize()) {
				return null;
			}
			if (!$pdf && !in_array(getimagesize("$dir/input")[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
				return null;
			}
			$deadline = time() + 24;
			$pages = 1;
			if ($pdf) {
				$info = $this->run($dir, $deadline, ['pdfinfo', 'input']);
				if (!preg_match('/^Pages:\s+(\d+)$/m', $info, $match) || ($pages = (int)$match[1]) < 1) {
					return null;
				}
			}
			$text = '';
			$ocr = false;
			$complete = $pages <= self::PAGES;
			try {
				for ($i = 1; $i <= min($pages, self::PAGES); $i++) {
					$range = ['-f', (string)$i, '-l', (string)$i];
					$page = $pdf ? $this->run($dir, $deadline, ['pdftotext', ...$range, '-nopgbrk', 'input', '-']) : '';
					if (!preg_match('/\pL/u', $page)) {
						if ($pdf) {
							$this->run($dir, $deadline, ['pdftoppm', ...$range, '-singlefile', '-scale-to', '1800', '-png', 'input', 'page']);
						}
						$page = $this->run($dir, $deadline, ['tesseract', $pdf ? 'page.png' : 'input', 'stdout', '-l', 'eng+deu']);
						$ocr = true;
					}
					if (!preg_match('/\pL/u', $page)) {
						$complete = false;
						continue;
					}
					$text .= trim($page) . "\n";
					if (strlen($text) > self::LENGTH) {
						$text = mb_strcut($text, 0, self::LENGTH);
						$complete = false;
						break;
					}
				}
			} catch (\RuntimeException) {
				// Out of time or a broken page. The pages before it still count.
				$complete = false;
			}
			if ($text === '') {
				return null;
			}
			$result = ['text' => trim($text), 'ocr' => $ocr, 'complete' => $complete];
			if ($thumbnail && $pdf) {
				try {
					$this->run($dir, $deadline, ['pdftoppm', '-f', '1', '-l', '1', '-singlefile', '-scale-to', '160', '-png', 'input', 'thumb']);
					$result['thumbnail'] = 'data:image/png;base64,' . base64_encode(file_get_contents("$dir/thumb.png"));
				} catch (\Throwable) {
					// Preview failure must not discard readable text.
				}
			}
			return $result;
		} catch (\Throwable) {
			return null;
		} finally {
			foreach (glob("$dir/*") as $path) {
				unlink($path);
			}
			rmdir($dir);
		}
	}

	private function run(string $dir, int $deadline, array $args): string {
		$remaining = $deadline - time();
		if ($remaining <= 0) {
			throw new \RuntimeException();
		}
		$args[0] = '/usr/bin/' . $args[0];
		$process = proc_open(['/usr/bin/timeout', '-s', 'KILL', (string)$remaining,
			'/usr/bin/prlimit', '--as=536870912', '--fsize=16777216', '--', ...$args], [
				['file', '/dev/null', 'r'], ['file', "$dir/output", 'w'], ['file', '/dev/null', 'w'],
			], $pipes, $dir, ['LC_ALL' => 'C', 'OMP_THREAD_LIMIT' => '1']);
		if (!$process || proc_close($process) !== 0) {
			throw new \RuntimeException();
		}
		return file_get_contents("$dir/output");
	}
}
