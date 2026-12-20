// Stems one word per line from stdin with the JS stemmer for the language in argv[2]. Test harness for
// StemmerTest; tests/stemwords.php does the same with the PHP stemmer.
import { createInterface } from 'node:readline';
import GermanStemmer from '../js/search/snowball/german-stemmer.js';
import EnglishStemmer from '../js/search/snowball/english-stemmer.js';

const Stemmer = { de: GermanStemmer, en: EnglishStemmer }[process.argv[2]];
if (!Stemmer) {
  console.error('usage: stemwords.mjs de|en');
  process.exit(2);
}
const stemmer = new Stemmer();
const out = [];
for await (const line of createInterface({ input: process.stdin, crlfDelay: Infinity })) {
  out.push(stemmer.stemWord(line), '\n');
}
process.stdout.write(out.join(''));
