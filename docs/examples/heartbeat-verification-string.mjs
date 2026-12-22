/**
 * Frame parser only. Call AFTER the existing SDK has authenticated/decrypted the
 * response and checked request association, session, safe code and daily value.
 * This function does not grant authorization or parse the application's data.
 */
export function readVerificationHeartbeat(verifiedPlaintext) {
    if (typeof verifiedPlaintext !== 'string') {
        throw new TypeError('Expected SDK-verified heartbeat plaintext');
    }
    const fields = verifiedPlaintext.split('|');
    if (fields.length < 10) {
        throw new Error('Incomplete heartbeat response');
    }
    const result = {
        code: fields[0],
        session: fields[1],
        appsafecode: fields[2],
        serverTime: fields[3],
        reportToken: fields[4],
        dailySignature: fields[5],
        protocol: null,
        verificationData: null,
    };
    if (result.code !== '5031') return result;

    const marker = fields.at(-1);
    if (marker !== 'runtime-string-v1') return result;
    if (fields.at(-2) !== '' || fields.at(-3) !== '') {
        throw new Error('Malformed verification-string frame');
    }
    // First six fields and last three fields are framing, everything between
    // belongs to the saved string, including literal pipes and empty segments.
    const value = fields.slice(6, -3).join('|');
    return {
        ...result,
        protocol: marker,
        verificationData: value === '' ? null : value,
    };
}
