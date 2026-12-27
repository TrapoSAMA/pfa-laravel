(() => {
    const root = document.getElementById('swagger-ui');
    const api = new URL(root.dataset.api);
    SwaggerUIBundle({
        dom_id: '#swagger-ui',
        url: root.dataset.spec,
        // Only change the immutable request passed to the display and copy controls.
        plugins: [() => ({
            wrapComponents: {
                curl: (Curl, { React }) => (props) => {
                    const request = props.request.update('headers', headers =>
                        headers?.map((value, name) =>
                            name.toLowerCase() === 'authorization' ? 'Bearer <TOKEN>' : value
                        )
                    );
                    return React.createElement(Curl, { ...props, request });
                },
            },
        })],
        validatorUrl: null,
        queryConfigEnabled: false,
        persistAuthorization: false,
        docExpansion: 'list',
        defaultModelsExpandDepth: -1,
        requestInterceptor(request) {
            const target = new URL(request.url, location.href);
            if (target.origin !== location.origin ||
                (target.href !== root.dataset.spec && !target.pathname.startsWith(api.pathname + '/'))) {
                throw new Error('Only this PFA installation is allowed.');
            }
            request.credentials = target.href === root.dataset.spec ? 'same-origin' : 'omit';
            return request;
        },
    });
})();
