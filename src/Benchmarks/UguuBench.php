<?php

declare(strict_types=1);

/*
 * Uguu
 *
 * @copyright Copyright (c) 2022-2024 Go Johansson (nokonoko) <neku@pomf.se>
 *
 * Note that this was previously distributed under the MIT license 2015-2022.
 *
 * If you are a company that wants to use Uguu I urge you to contact me to
 * solve any potential license issues rather then using pre-2022 code.
 *
 * A special thanks goes out to the open source community around the world
 * for supporting and being the backbone of projects like Uguu.
 *
 * This project can be found at <https://github.com/nokonoko/Uguu>.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace Pomf\Uguu\Benchmarks;

use Pomf\Uguu\Classes\Upload;

class UguuBench
{
    public function handleFiles(string $outputFormat, array $files): void
    {
        $upload = new Upload($outputFormat);
        $filesInfo = $upload->reFiles($files);
        $fCount = count($filesInfo);
        $upload->fingerPrint($fCount, (int) array_sum(array_column($filesInfo, 'SIZE')));
        // In benchmark mode the rate limiter would reject repeated runs.
        if (empty($upload->connector()->CONFIG['BENCHMARK_MODE'])) {
            $upload->checkRateLimit();
        }
        $res = [];
        for ($i = 0; $i < $fCount; $i++) {
            // uploadFile() reads $upload->FILE_INFO; reFiles() leaves only the
            // last entry there, so reset it for each file.
            $upload->FILE_INFO = $filesInfo[$i];
            $res[] = $upload->uploadFile();
        }
        if (!empty($res)) {
            $upload->send($res);
        }
    }

    public function handleUp(): void
    {
        $origServer = $_SERVER;
        $origFiles = $_FILES;
        $origGet = $_GET;
        $fixture = __DIR__ . '/file.jpg';
        $tmp = tempnam(sys_get_temp_dir(), 'uguu-bench-');
        if ($tmp === false || !copy($fixture, $tmp)) {
            if ($tmp !== false && is_file($tmp)) {
                unlink($tmp);
            }
            throw new \RuntimeException('Could not copy benchmark fixture to a temporary file.');
        }

        try {
            $_SERVER = [
                'HTTP_USER_AGENT' => 'curl/8.4.0',
                'REMOTE_ADDR' => '1.2.3.4',
            ];
            $_FILES = [
                'files' => [
                    'name' => [0 => 'file.jpg'],
                    'full_path' => [0 => 'file.jpg'],
                    'type' => [0 => 'image/jpeg'],
                    'tmp_name' => [0 => $tmp],
                    'error' => [0 => 0],
                    'size' => [0 => (int) filesize($tmp)],
                ],
            ];
            $_GET['output'] = 'benchmark';
            $this->handleFiles('benchmark', $_FILES['files']);
        } finally {
            $_SERVER = $origServer;
            $_FILES = $origFiles;
            $_GET = $origGet;
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /**
     * @Revs(500)
     * @Iterations(15)
     */
    public function benchTest(): void
    {
        $this->handleUp();
    }
}
