(() => {
    const root = document.getElementById('swagger-ui');
    const api = new URL(root.dataset.api);
    SwaggerUIBundle({
        dom_id: '#swagger-ui',
        url: root.dataset.spec,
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
