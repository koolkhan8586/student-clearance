export const norm = (str: unknown): string =>
  str ? str.toString().toLowerCase().replace(/[^a-z0-9]/g, '') : '';

export const rowIdKey = (id: unknown): string => (id == null ? '' : String(id));

export const isLoanBank = (bank: unknown): boolean => norm(bank) === 'loan';

export const sameRowId = (a: unknown, b: unknown): boolean => rowIdKey(a) === rowIdKey(b);

export const canonicalReg = (str: unknown): string =>
  str ? str.toString().toUpperCase().replace(/[^A-Z0-9]/g, '') : '';

/** Degree prefix before the first batch code "05" (e.g. BSCAF052430051 → BSCAF). */
export const parseDegreeFromReg = (regNo: unknown): string => {
  const canonical = canonicalReg(regNo);
  const pos = canonical.indexOf('05');
  if (pos <= 0) return '';
  return canonical.slice(0, pos);
};

/** Legacy index.html correctedStudents: degree always follows reg_no prefix. */
export const syncDegreeFromReg = <T extends { reg_no?: string; degree?: string }>(student: T): T => {
  const degree = parseDegreeFromReg(student.reg_no);
  if (degree && student.degree !== degree) {
    return { ...student, degree };
  }
  return student;
};

export const num = (n: unknown): string =>
  parseFloat(String(n || 0)).toLocaleString('en-US');

export const getTermRank = (sem: string | undefined): number => {
  const s = (sem || '').toLowerCase();
  if (s.includes('fall')) return 1;
  if (s.includes('spring')) return 2;
  if (s.includes('summer')) return 3;
  return 4;
};

const ONES = [
  '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
  'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen',
];
const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

const threeDigitsToWords = (n: number): string => {
  let out = '';
  if (n >= 100) {
    out += `${ONES[Math.floor(n / 100)]} Hundred`;
    n %= 100;
    if (n) out += ' ';
  }
  if (n >= 20) {
    out += TENS[Math.floor(n / 10)];
    if (n % 10) out += ` ${ONES[n % 10]}`;
  } else if (n > 0) {
    out += ONES[n];
  }
  return out;
};

/** Pakistani Rupees in words, using the Lakh/Crore grouping (e.g. 150000 -> "One Lakh Fifty Thousand"). */
export const amountInWords = (amount: unknown): string => {
  const value = Math.round(Math.abs(parseFloat(String(amount || 0))));
  if (value === 0) return 'Rupees Zero Only';

  let n = value;
  const crore = Math.floor(n / 10000000);
  n %= 10000000;
  const lakh = Math.floor(n / 100000);
  n %= 100000;
  const thousand = Math.floor(n / 1000);
  n %= 1000;
  const hundred = n;

  const parts: string[] = [];
  if (crore) parts.push(`${threeDigitsToWords(crore)} Crore`);
  if (lakh) parts.push(`${threeDigitsToWords(lakh)} Lakh`);
  if (thousand) parts.push(`${threeDigitsToWords(thousand)} Thousand`);
  if (hundred) parts.push(threeDigitsToWords(hundred));

  return `Rupees ${parts.join(' ')} Only`;
};
