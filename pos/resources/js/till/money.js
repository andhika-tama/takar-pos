// Mirrors angka()/rupiah() in app/helpers.php. Integer rupiah only: 12500 -> "Rp12.500".

export const angka = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');

export const rupiah = (n) => `Rp${angka(n)}`;
