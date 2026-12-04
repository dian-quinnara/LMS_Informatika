// Editor soal: tampilkan isian sesuai tipe soal (pilihan ganda, benar/salah, menjodohkan).
// Tanpa JavaScript semua isian tetap tampil; server hanya membaca isian untuk tipe yang dipilih.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-question-type]').forEach((select) => {
        const form = select.closest('form');
        const sync = () => {
            form.querySelectorAll('[data-type-section]').forEach((section) => {
                section.hidden = section.dataset.typeSection !== select.value;
            });
        };
        select.addEventListener('change', sync);
        sync();
    });

    // Penyusun kuis: hitung jumlah soal dan total poin yang dipilih.
    document.querySelectorAll('[data-quiz-builder]').forEach((form) => {
        const output = form.querySelector('[data-quiz-total]');
        const update = () => {
            const checked = [...form.querySelectorAll('input[name="question_ids[]"]:checked')];
            const points = checked.reduce((sum, input) => sum + Number(input.dataset.points || 0), 0);
            output.textContent = `${checked.length} SOAL · ${points} POIN`;
        };
        form.addEventListener('change', update);
        update();
    });
});
