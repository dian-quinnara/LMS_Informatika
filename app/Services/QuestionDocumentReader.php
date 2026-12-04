<?php

namespace App\Services;

use App\Support\SimpleXlsx;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use SimpleXMLElement;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

/**
 * Membaca teks dari dokumen soal: PDF (smalot/pdfparser) dan Word .docx (tanpa ext-zip).
 * Format .doc lama ditolak dengan pesan yang jelas karena isinya tidak dapat dibaca dengan andal.
 */
class QuestionDocumentReader
{
    private const NS_WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const MAX_TEXT_LENGTH = 300_000;

    /**
     * @throws RuntimeException pesan siap ditampilkan ke admin
     */
    public function extract(UploadedFile $file): string
    {
        $extension = strtolower($file->getClientOriginalExtension());

        $text = match ($extension) {
            'pdf' => $this->pdf($file->getRealPath()),
            'docx' => $this->docx((string) file_get_contents($file->getRealPath())),
            'doc' => throw new RuntimeException('Format Word lama (.doc) belum dapat dibaca otomatis. Buka file di Word lalu simpan ulang sebagai .docx atau PDF, kemudian unggah kembali.'),
            default => throw new RuntimeException('Format file tidak didukung. Unggah PDF atau Word (.docx).'),
        };

        $text = trim(preg_replace("/[ \t\x{00A0}]+/u", ' ', str_replace(["\r\n", "\r"], "\n", $text)) ?? '');

        if ($text === '') {
            throw new RuntimeException('Dokumen tidak berisi teks yang dapat dibaca. Bila soal berupa hasil pindaian/gambar, ketik ulang soal atau gunakan file yang berisi teks.');
        }

        return mb_substr($text, 0, self::MAX_TEXT_LENGTH);
    }

    private function pdf(string $path): string
    {
        try {
            $document = (new PdfParser)->parseFile($path);

            return $document->getText();
        } catch (Throwable) {
            throw new RuntimeException('PDF tidak dapat dibaca. File mungkin rusak, terkunci kata sandi, atau bukan PDF yang valid.');
        }
    }

    /**
     * Ambil paragraf dari word/document.xml. Penomoran otomatis Word (1., 2. / a., b.)
     * dituliskan kembali sebagai teks agar soal dan pilihan dapat dikenali.
     */
    public function docx(string $bytes): string
    {
        try {
            $entries = SimpleXlsx::xmlEntries($bytes);
        } catch (RuntimeException) {
            throw new RuntimeException('File Word tidak valid atau rusak. Pastikan file berformat .docx.');
        }

        if (! isset($entries['word/document.xml'])) {
            throw new RuntimeException('File Word tidak valid: isi dokumen tidak ditemukan.');
        }

        $formats = isset($entries['word/numbering.xml']) ? $this->numberingFormats($entries['word/numbering.xml']) : [];
        $document = $this->loadXml($entries['word/document.xml']);
        $lines = [];
        $questionNumber = 0;
        $letterNumber = 0;

        foreach ($document->xpath('//w:body//w:p') ?: [] as $paragraph) {
            $paragraph->registerXPathNamespace('w', self::NS_WORD);
            $text = '';
            foreach ($paragraph->xpath('.//w:t|.//w:tab|.//w:br') ?: [] as $node) {
                $text .= match ($node->getName()) {
                    't' => (string) $node,
                    'tab' => ' ',
                    default => "\n",
                };
            }

            $numId = (string) ($paragraph->xpath('./w:pPr/w:numPr/w:numId/@w:val')[0] ?? '');
            $level = (string) ($paragraph->xpath('./w:pPr/w:numPr/w:ilvl/@w:val')[0] ?? '0');
            if ($numId !== '' && $numId !== '0' && trim($text) !== '') {
                $format = $formats[$numId][$level] ?? ($level === '0' ? 'decimal' : 'lowerLetter');
                if (str_contains(strtolower($format), 'letter')) {
                    $text = chr(ord('a') + min($letterNumber++, 25)).'. '.$text;
                } elseif ($format !== 'bullet' && $format !== 'none') {
                    $text = (++$questionNumber).'. '.$text;
                    $letterNumber = 0;
                }
            }

            $lines[] = $text;
        }

        return implode("\n", $lines);
    }

    /**
     * numId => [ilvl => numFmt] dari word/numbering.xml.
     *
     * @return array<string, array<string, string>>
     */
    private function numberingFormats(string $xml): array
    {
        $numbering = $this->loadXml($xml);
        $abstract = [];
        foreach ($numbering->xpath('//w:abstractNum') ?: [] as $node) {
            $node->registerXPathNamespace('w', self::NS_WORD);
            $id = (string) ($node->xpath('./@w:abstractNumId')[0] ?? '');
            foreach ($node->xpath('./w:lvl') ?: [] as $level) {
                $level->registerXPathNamespace('w', self::NS_WORD);
                $abstract[$id][(string) ($level->xpath('./@w:ilvl')[0] ?? '0')] = (string) ($level->xpath('./w:numFmt/@w:val')[0] ?? 'decimal');
            }
        }

        $formats = [];
        foreach ($numbering->xpath('//w:num') ?: [] as $node) {
            $node->registerXPathNamespace('w', self::NS_WORD);
            $formats[(string) ($node->xpath('./@w:numId')[0] ?? '')] = $abstract[(string) ($node->xpath('./w:abstractNumId/@w:val')[0] ?? '')] ?? [];
        }

        return $formats;
    }

    private function loadXml(string $xml): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET mencegah pemuatan entitas eksternal dari jaringan.
        $element = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($element === false) {
            throw new RuntimeException('Isi file Word tidak dapat dibaca.');
        }

        $element->registerXPathNamespace('w', self::NS_WORD);

        return $element;
    }
}
