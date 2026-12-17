// Looks for names of people with the Desert Ant Redact model, on this machine.
// Input: one JSON array [place, text] per line. Output: "place<TAB>count" lines. The names themselves are never printed.
// Run by src/NameCheck.php: node names.mjs FOLDER, where FOLDER holds node_modules/@desert-ant-labs/redact.
import { createInterface } from 'node:readline';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

// The model loses names in a long text: from about 170 characters on some of them, above 400 all. So it gets one short piece at a time.
const MAX = 120;

export function pieces(text) {
  const out = [];
  for (const sentence of text.split(/(?<=[.!?:;])\s+|\s*[\r\n|]+\s*/)) {
    let piece = '';
    for (const word of sentence.split(/\s+/)) {
      if (piece && piece.length + word.length >= MAX) {
        out.push(piece);
        piece = piece.split(' ').at(-1); // a name can stand on the border
      }
      piece += (piece ? ' ' : '') + word;
    }
    out.push(piece);
  }
  // A name has a capital letter. The rest does not need the model.
  return out.filter((p) => p.length <= 1000 && /\p{Lu}\p{Ll}/u.test(p));
}

async function main(folder) {
  const { Redact } = await import(pathToFileURL(path.join(folder, 'node_modules/@desert-ant-labs/redact/node.js')));
  const model = await Redact.load();
  const names = async (text) => (await model.redaction(text, { labels: ['GIVEN_NAME', 'SURNAME'] })).items.length;
  // Where Core ML cannot work, the model finds nothing and gives no error.
  const selfTest = async () => {
    if ((await names('Bitte rufen Sie Anna Muster an.')) < 2) {
      throw new Error('the model does not find a name in its self-test');
    }
  };
  await selfTest();
  const seen = new Map();
  const found = new Map();
  for await (const line of createInterface({ input: process.stdin, crlfDelay: Infinity })) {
    const [place, text] = JSON.parse(line);
    let hit = false;
    for (const piece of pieces(text)) {
      if (!seen.has(piece)) {
        seen.set(piece, (await names(piece)) > 0);
      }
      hit ||= seen.get(piece);
    }
    if (hit) {
      found.set(place, (found.get(place) ?? 0) + 1);
    }
  }
  await selfTest();
  for (const [place, count] of found) {
    process.stdout.write(`${place}\t${count}\n`);
  }
  process.stdout.write(`done\t${seen.size}\n`);
  model.dispose();
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main(process.argv[2]).catch((e) => {
    process.stderr.write(`${e.message.split('\n')[0]}\n`);
    process.exitCode = 1;
  });
}
