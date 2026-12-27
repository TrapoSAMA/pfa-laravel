import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

test('Swagger cURL receives a redacted copy without changing the API credentials', () => {
    let options;
    const dataset = { api: 'https://example.test/api/v1', spec: 'https://example.test/openapi.json' };
    runInNewContext(readFileSync(new URL('../../public/js/api-docs.js', import.meta.url), 'utf8'), {
        document: { getElementById: () => ({ dataset }) },
        URL,
        SwaggerUIBundle: config => { options = config; },
    });

    const React = { createElement: (Component, props) => Component(props) };
    const render = options.plugins[0]().wrapComponents.curl(props => props.request, { React });
    for (const key of ['Authorization', 'authorization', 'AUTHORIZATION']) {
        const headers = Object.freeze({ [key]: 'Bearer test-secret', Accept: 'application/json' });
        // Model the immutable update and map methods used by Swagger UI.
        const request = {
            headers,
            update(field, change) {
                assert.equal(field, 'headers');
                return { headers: change({
                    map: fn => Object.fromEntries(Object.entries(headers).map(([k, v]) => [k, fn(v, k)])),
                }) };
            },
        };
        const displayed = render({ request });
        assert.equal(displayed.headers[key], 'Bearer <TOKEN>');
        assert.equal(displayed.headers.Accept, headers.Accept);
        assert.equal(request.headers[key], 'Bearer test-secret');
    }
});
