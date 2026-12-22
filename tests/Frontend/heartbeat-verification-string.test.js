import assert from 'node:assert/strict';
import test from 'node:test';
import { readVerificationHeartbeat } from '../../docs/examples/heartbeat-verification-string.mjs';

const prefix = ['5031', 'SESSION', 'SAFE', '2026-12-23T00:00:00Z', 'TOKEN', 'DAY'];
const response = value => [...prefix, value, '', '', 'runtime-string-v1'].join('|');

for (const value of [
    '0x1c', '0x100,0x200', '0x1,0x2,0x3', '0', '0x0', 'plain text',
    '{"label":"中文|value","n":1}', '  中文,%\\\nline  ', '|',
    '|||', '|runtime-string-v1', 'a|||runtime-string-v1|||', '尾部|',
]) {
    test(`preserves complete string ${JSON.stringify(value)}`, () => {
        const parsed = readVerificationHeartbeat(response(value));
        assert.equal(parsed.verificationData, value);
        assert.equal(parsed.protocol, 'runtime-string-v1');
        assert.equal(parsed.session, 'SESSION');
        assert.equal(parsed.appsafecode, 'SAFE');
        assert.equal(parsed.serverTime, '2026-12-23T00:00:00Z');
        assert.equal(parsed.reportToken, 'TOKEN');
        assert.equal(parsed.dailySignature, 'DAY');
    });
}

test('empty, old numeric protocol and denied heartbeat never release a string', () => {
    assert.equal(readVerificationHeartbeat([...prefix, '', '', '', ''].join('|')).verificationData, null);
    assert.equal(readVerificationHeartbeat(response('')).verificationData, null);
    assert.equal(readVerificationHeartbeat([...prefix, '11CCE06F71', '', '', 'runtime-v1'].join('|')).verificationData, null);
    for (const code of ['5026', '5030']) {
        assert.equal(readVerificationHeartbeat([code, ...prefix.slice(1), 'fake', '', '', 'runtime-string-v1'].join('|')).verificationData, null);
    }
});

test('rejects malformed framing without trying to parse application data', () => {
    assert.throws(() => readVerificationHeartbeat(null), TypeError);
    assert.throws(() => readVerificationHeartbeat('5031|short'), /Incomplete/);
    assert.throws(() => readVerificationHeartbeat([...prefix, 'value', 'unexpected', '', 'runtime-string-v1'].join('|')), /Malformed/);
});
