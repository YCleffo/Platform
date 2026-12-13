/*
 * QR Code generator library (TypeScript), Project Nayuki, MIT License.
 * Local vendor copy; no runtime dependency on qrcode.vue.
 *
 * Copyright (c) Project Nayuki. (MIT License)
 * https://www.nayuki.io/page/qr-code-generator-library
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy of
 * this software and associated documentation files (the "Software"), to deal in
 * the Software without restriction, including without limitation the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of
 * the Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 * - The above copyright notice and this permission notice shall be included in
 *   all copies or substantial portions of the Software.
 * - The Software is provided "as is", without warranty of any kind, express or
 *   implied, including but not limited to the warranties of merchantability,
 *   fitness for a particular purpose and noninfringement. In no event shall the
 *   authors or copyright holders be liable for any claim, damages or other
 *   liability, whether in an action of contract, tort or otherwise, arising from,
 *   out of or in connection with the Software or the use or other dealings in the
 *   Software.
 */
// Appends the given number of low-order bits of the given value
// to the given buffer. Requires 0 <= len <= 31 and 0 <= val < 2^len.
export function appendBits(val: number, len: number, bb: number[]) {
  if (len < 0 || len > 31 || val >>> len != 0) throw new RangeError('Value out of range');
  for (let i = len - 1; i >= 0; i--)
    // Append bit by bit
    bb.push((val >>> i) & 1);
}

/*
 * Describes how a segment's data bits are interpreted. Immutable.
 */
class Mode {
  static readonly NUMERIC = new Mode(0x1, [10, 12, 14]);
  static readonly ALPHANUMERIC = new Mode(0x2, [9, 11, 13]);
  static readonly BYTE = new Mode(0x4, [8, 16, 16]);
  static readonly KANJI = new Mode(0x8, [8, 10, 12]);
  static readonly ECI = new Mode(0x7, [0, 0, 0]);
  constructor(
    readonly modeBits: number,
    private readonly numBitsCharCount: readonly [number, number, number],
  ) {}
  numCharCountBits(version: number) {
    return this.numBitsCharCount[version < 10 ? 0 : version < 27 ? 1 : 2];
  }
}
/*---- Data segment class ----*/
/*
 * A segment of character/binary/control data in a QR Code symbol.
 * Instances of this class are immutable.
 * The mid-level way to create a segment is to take the payload data
 * and call a static factory function such as QrSegment.makeNumeric().
 * The low-level way to create a segment is to custom-make the bit buffer
 * and call the QrSegment() constructor with appropriate values.
 * This segment class imposes no length restrictions, but QR Codes have restrictions.
 * Even in the most favorable conditions, a QR Code can only hold 7089 characters of data.
 * Any segment longer than this is meaningless for the purpose of generating QR Codes.
 */
export class QrSegment {
  static readonly Mode = Mode;
  private readonly bitData: number[];
  constructor(
    readonly mode: Mode,
    readonly numChars: number,
    bitData: readonly number[],
  ) {
    if (numChars < 0) throw new RangeError('Invalid argument');
    this.bitData = bitData.slice();
  }
  /*-- Static factory functions (mid level) --*/
  // Returns a segment representing the given binary data encoded in
  // byte mode. All input byte arrays are acceptable. Any text string
  // can be converted to UTF-8 bytes and encoded as a byte mode segment.
  static makeBytes(data: ArrayLike<number>) {
    const bb: number[] = [];
    for (let i = 0; i < data.length; i++) {
      const b = data[i]!;
      appendBits(b, 8, bb);
    }
    return new QrSegment(QrSegment.Mode.BYTE, data.length, bb);
  }
  // Returns a segment representing the given string of decimal digits encoded in numeric mode.
  static makeNumeric(digits: string) {
    if (!QrSegment.isNumeric(digits))
      throw new RangeError('String contains non-numeric characters');
    const bb: number[] = [];
    for (let i = 0; i < digits.length;) {
      // Consume up to 3 digits per iteration
      const n = Math.min(digits.length - i, 3);
      appendBits(parseInt(digits.substring(i, i + n), 10), n * 3 + 1, bb);
      i += n;
    }
    return new QrSegment(QrSegment.Mode.NUMERIC, digits.length, bb);
  }
  // Returns a segment representing the given text string encoded in alphanumeric mode.
  // The characters allowed are: 0 to 9, A to Z (uppercase only), space,
  // dollar, percent, asterisk, plus, hyphen, period, slash, colon.
  static makeAlphanumeric(text: string) {
    if (!QrSegment.isAlphanumeric(text))
      throw new RangeError('String contains unencodable characters in alphanumeric mode');
    const bb: number[] = [];
    let i;
    for (i = 0; i + 2 <= text.length; i += 2) {
      // Process groups of 2
      let temp = QrSegment.ALPHANUMERIC_CHARSET.indexOf(text.charAt(i)) * 45;
      temp += QrSegment.ALPHANUMERIC_CHARSET.indexOf(text.charAt(i + 1));
      appendBits(temp, 11, bb);
    }
    if (i < text.length)
      // 1 character remaining
      appendBits(QrSegment.ALPHANUMERIC_CHARSET.indexOf(text.charAt(i)), 6, bb);
    return new QrSegment(QrSegment.Mode.ALPHANUMERIC, text.length, bb);
  }
  // Returns a new mutable list of zero or more segments to represent the given Unicode text string.
  // The result may use various segment modes and switch modes to optimize the length of the bit stream.
  static makeSegments(text: string) {
    // Select the most efficient segment encoding automatically
    if (text == '') return [];
    else if (QrSegment.isNumeric(text)) return [QrSegment.makeNumeric(text)];
    else if (QrSegment.isAlphanumeric(text)) return [QrSegment.makeAlphanumeric(text)];
    else return [QrSegment.makeBytes(QrSegment.toUtf8ByteArray(text))];
  }
  // Returns a segment representing an Extended Channel Interpretation
  // (ECI) designator with the given assignment value.
  static makeEci(assignVal: number) {
    const bb: number[] = [];
    if (assignVal < 0) throw new RangeError('ECI assignment value out of range');
    else if (assignVal < 1 << 7) appendBits(assignVal, 8, bb);
    else if (assignVal < 1 << 14) {
      appendBits(2, 2, bb);
      appendBits(assignVal, 14, bb);
    } else if (assignVal < 1000000) {
      appendBits(6, 3, bb);
      appendBits(assignVal, 21, bb);
    } else throw new RangeError('ECI assignment value out of range');
    return new QrSegment(QrSegment.Mode.ECI, 0, bb);
  }
  // Tests whether the given string can be encoded as a segment in numeric mode.
  // A string is encodable iff each character is in the range 0 to 9.
  static isNumeric(text: string) {
    return QrSegment.NUMERIC_REGEX.test(text);
  }
  // Tests whether the given string can be encoded as a segment in alphanumeric mode.
  // A string is encodable iff each character is in the following set: 0 to 9, A to Z
  // (uppercase only), space, dollar, percent, asterisk, plus, hyphen, period, slash, colon.
  static isAlphanumeric(text: string) {
    return QrSegment.ALPHANUMERIC_REGEX.test(text);
  }
  /*-- Methods --*/
  // Returns a new copy of the data bits of this segment.
  getData() {
    return this.bitData.slice(); // Make defensive copy
  }
  // (Package-private) Calculates and returns the number of bits needed to encode the given segments at
  // the given version. The result is infinity if a segment has too many characters to fit its length field.
  static getTotalBits(segs: readonly QrSegment[], version: number) {
    let result = 0;
    for (const seg of segs) {
      const ccbits = seg.mode.numCharCountBits(version);
      if (seg.numChars >= 1 << ccbits) return Infinity; // The segment's length doesn't fit the field's bit width
      result += 4 + ccbits + seg.bitData.length;
    }
    return result;
  }
  // Returns a new array of bytes representing the given string encoded in UTF-8.
  static toUtf8ByteArray(str: string) {
    str = encodeURI(str);
    const result: number[] = [];
    for (let i = 0; i < str.length; i++) {
      if (str.charAt(i) != '%') result.push(str.charCodeAt(i));
      else {
        result.push(parseInt(str.substring(i + 1, i + 3), 16));
        i += 2;
      }
    }
    return result;
  }
  /*-- Constants --*/
  // Describes precisely all strings that are encodable in numeric mode.
  static readonly NUMERIC_REGEX = /^[0-9]*$/;
  // Describes precisely all strings that are encodable in alphanumeric mode.
  static readonly ALPHANUMERIC_REGEX = /^[A-Z0-9 $%*+.\/:-]*$/;
  // The set of all legal characters in alphanumeric mode,
  // where each character value maps to the index in the string.
  static readonly ALPHANUMERIC_CHARSET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';
}
