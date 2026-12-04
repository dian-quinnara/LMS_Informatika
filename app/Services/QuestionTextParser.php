<?php

namespace App\Services;

use App\Support\QuestionKey;

/**
 * Mengenali soal dari teks dokumen dengan pola umum:
 *   1. Teks soal                       (nomor soal)
 *   a. / A. / a) pilihan               (pilihan ganda A–E)
 *   Kunci: B   /  Jawaban: Benar       (kunci per soal)
 *   Pembahasan: ...                    (penjelasan)
 *   istilah = pasangan                 (soal menjodohkan/pasangkan)
 *   Kunci Jawaban  1. B  2. C ...      (tabel kunci di akhir dokumen)
 *
 * Hasil selalu berupa draf. Kunci yang tidak ditemukan tidak pernah ditebak;
 * soal yang meragukan diberi catatan agar diperiksa admin.
 */
class QuestionTextParser
{
    public const MAX_QUESTIONS = 200;

    private const KEY_LINE = '/^(?:kunci(?:\s+jawaban)?|jawaban(?:\s+(?:yang\s+)?benar)?|answer(?:\s+key)?)\s*[:=]\s*(.+)$/iu';

    private const KEY_SECTION = '/^kunci\s+jawaban\s*:?\s*(.*)$/iu';

    private const EXPLANATION_LINE = '/^(?:pembahasan|penjelasan)\s*[:=]\s*(.*)$/iu';

    private const QUESTION_LINE = '/^(\d{1,3})\s*[.)]\s*(.+)$/u';

    private const OPTION_LINE = '/^([A-Ea-e])\s*[.)]\s*(.+)$/u';

    private const PAIR_LINE = '/^(.+?)\s*(?:=>|->|→|=|\s—\s|\s–\s)\s*(.+)$/u';

    /**
     * @return list<array{input: array<string, mixed>, issues: list<string>}>
     */
    public function parse(string $text): array
    {
        $questions = [];
        $keyTable = [];
        $current = null;
        $mode = 'prompt';
        $inKeySection = false;

        foreach ($this->lines($text) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            if ($inKeySection || preg_match(self::KEY_SECTION, $line, $match) && ($current === null || $match[1] === '' || preg_match('/^\d/u', $match[1]))) {
                $inKeySection = true;
                $this->collectKeyTable($line, $keyTable);

                continue;
            }

            if (preg_match(self::QUESTION_LINE, $line, $match)) {
                if ($current !== null) {
                    $questions[] = $current;
                }
                if (count($questions) >= self::MAX_QUESTIONS) {
                    $current = null;
                    break;
                }
                $current = ['number' => (int) $match[1], 'prompt' => $match[2], 'options' => [], 'key' => null, 'explanation' => null, 'pairs' => [], 'stray' => false];
                $mode = 'prompt';

                continue;
            }

            if ($current === null) {
                continue; // Judul/identitas dokumen sebelum soal pertama.
            }

            if (preg_match(self::KEY_LINE, $line, $match)) {
                $current['key'] = trim($match[1]);
                $mode = 'after';
            } elseif (preg_match(self::EXPLANATION_LINE, $line, $match)) {
                $current['explanation'] = trim($match[1]);
                $mode = 'explanation';
            } elseif ($mode === 'explanation') {
                $current['explanation'] = trim($current['explanation'].' '.$line);
            } elseif (in_array($mode, ['prompt', 'options'], true) && preg_match(self::OPTION_LINE, $line, $match)) {
                $current['options'][strtoupper($match[1])] = trim($match[2]);
                $mode = 'options';
            } elseif ($this->isMatchingPrompt($current['prompt']) && in_array($mode, ['prompt', 'pairs'], true) && preg_match(self::PAIR_LINE, $line, $match)) {
                $current['pairs'][] = ['left' => trim($match[1]), 'right' => trim($match[2])];
                $mode = 'pairs';
            } elseif ($mode === 'prompt') {
                $current['prompt'] .= "\n".$line;
            } elseif ($mode === 'options' && $current['options'] !== []) {
                $lastKey = array_key_last($current['options']);
                $current['options'][$lastKey] .= ' '.$line;
            } else {
                $current['stray'] = true;
            }
        }

        if ($current !== null && count($questions) < self::MAX_QUESTIONS) {
            $questions[] = $current;
        }

        return array_map(fn (array $question) => $this->toDraft($question, $keyTable), $questions);
    }

    /**
     * Pecah baris; pilihan yang tertulis sebaris ("a. x  b. y  c. z", umum pada PDF) dipisah per pilihan.
     *
     * @return list<string>
     */
    private function lines(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\n+/u', $text) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^[Aa]\s*[.)]\s/u', $line) && preg_match('/\s[Bb]\s*[.)]\s/u', $line)) {
                array_push($lines, ...(preg_split('/\s+(?=[B-Eb-e]\s*[.)]\s)/u', $line) ?: [$line]));
            } else {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * @param  array<int, string>  $keyTable
     */
    private function collectKeyTable(string $line, array &$keyTable): void
    {
        preg_match_all('/(\d{1,3})\s*[.)\-:=]?\s*(benar|salah|[A-Ea-e])(?![a-z])/iu', $line, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $keyTable[(int) $match[1]] = $match[2];
        }
    }

    private function isMatchingPrompt(string $prompt): bool
    {
        return (bool) preg_match('/\b(jodohkan|pasangkan|cocokkan|menjodohkan)\b/iu', $prompt);
    }

    /**
     * @param  array<string, mixed>  $question
     * @param  array<int, string>  $keyTable
     * @return array{input: array<string, mixed>, issues: list<string>}
     */
    private function toDraft(array $question, array $keyTable): array
    {
        $issues = [];
        $key = $question['key'] ?? ($keyTable[$question['number']] ?? null);
        $prompt = trim($question['prompt']);
        $options = $question['options'];
        $input = ['prompt' => $prompt, 'explanation' => $question['explanation'], 'category' => 'LOTS', 'points' => 1];

        if (mb_strlen($prompt) < 5) {
            $issues[] = 'Teks soal sangat pendek; periksa hasil pembacaan.';
        }
        if ($question['stray']) {
            $issues[] = 'Ada baris yang tidak dikenali di soal ini; bandingkan dengan dokumen asli.';
        }

        $lowerOptions = array_map(fn ($text) => mb_strtolower(trim($text, ' .')), $options);
        $isTrueFalseOptions = count($options) === 2 && array_values($lowerOptions) === ['benar', 'salah'];

        if ($question['pairs'] !== []) {
            $input += ['type' => 'matching', 'pairs' => $question['pairs']];
            $issues[] = 'Pasangan jawaban diambil sesuai urutan baris di dokumen; pastikan setiap pasangan sudah benar.';
            if (count($question['pairs']) < QuestionKey::MIN_PAIRS) {
                $issues[] = 'Pasangan yang terbaca kurang dari '.QuestionKey::MIN_PAIRS.'.';
            }
        } elseif ($isTrueFalseOptions || ($options === [] && $this->looksTrueFalse($prompt, $key))) {
            $tfKey = $this->trueFalseKey($key, $isTrueFalseOptions ? $options : []);
            $input += ['type' => 'tf', 'tf_answer' => $tfKey];
            if ($tfKey === null) {
                $issues[] = $key === null ? 'Kunci jawaban tidak ditemukan. Pilih Benar atau Salah secara manual.' : 'Kunci jawaban "'.$key.'" tidak dapat dibaca sebagai Benar/Salah.';
            }
        } else {
            $letters = array_keys($options);
            $choices = array_fill_keys(QuestionKey::MC_KEYS, '');
            foreach ($options as $letter => $textValue) {
                $choices[$letter] = $textValue;
            }
            $correct = $this->multipleChoiceKey($key, $options);
            $input += ['type' => 'mc', 'choices' => $choices, 'correct_answer' => $correct];

            if (count($options) < 2) {
                $issues[] = 'Pilihan jawaban tidak terbaca lengkap (minimal dua).';
            } elseif ($letters !== array_slice(QuestionKey::MC_KEYS, 0, count($letters))) {
                $issues[] = 'Huruf pilihan tidak berurutan; ada pilihan yang mungkin terlewat.';
            }
            if ($key === null) {
                $issues[] = 'Kunci jawaban tidak ditemukan. Isi kunci secara manual.';
            } elseif ($correct === null) {
                $issues[] = 'Kunci jawaban "'.$key.'" tidak cocok dengan pilihan yang ada.';
            }
        }

        return ['input' => $input, 'issues' => $issues];
    }

    private function looksTrueFalse(string $prompt, ?string $key): bool
    {
        return (bool) preg_match('/\(\s*B\s*\/\s*S\s*\)|benar\s+atau\s+salah|benar\s*\/\s*salah/iu', $prompt)
            || ($key !== null && preg_match('/^(benar|salah)$/iu', trim($key, ' .')));
    }

    /**
     * @param  array<string, string>  $options
     */
    private function trueFalseKey(?string $key, array $options): ?string
    {
        if ($key === null) {
            return null;
        }

        $value = mb_strtolower(trim($key, ' .'));
        if (isset($options[strtoupper($value)])) {
            $value = mb_strtolower(trim($options[strtoupper($value)], ' .'));
        }

        return match ($value) {
            'benar', 'b', 'true', 't' => 'B',
            'salah', 's', 'false', 'f' => 'S',
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $options
     */
    private function multipleChoiceKey(?string $key, array $options): ?string
    {
        if ($key === null) {
            return null;
        }

        if (preg_match('/^([A-Ea-e])(?:\s*[.)]|\s|$)/u', $key, $match) && isset($options[strtoupper($match[1])])) {
            return strtoupper($match[1]);
        }

        foreach ($options as $letter => $text) {
            if (mb_strtolower(trim($text, ' .')) === mb_strtolower(trim($key, ' .'))) {
                return $letter;
            }
        }

        return null;
    }
}
