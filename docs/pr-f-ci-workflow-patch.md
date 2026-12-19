# PR F — CI workflow patch (apply manually)

The GitHub integration used by Muse cannot write `.github/workflows/`
(403 "Resource not accessible by integration"), so Lorenz must add these
steps to `.github/workflows/php.yml` before the PHPStan step. They run the
real HTTP/WebSocket + regeneration lifecycle JS tests via `npm ci` from
`public/package-lock.json`, and the Python agent suite from the pinned
requirements, on both PHP matrix jobs.

```yaml
      - name: Setup Node.js
        uses: actions/setup-node@v4
        with:
          node-version: '24.3.0'
          cache: npm
          cache-dependency-path: public/package-lock.json

      - name: JavaScript tests (real HTTP/WebSocket)
        working-directory: public
        run: |
          npm ci --ignore-scripts --no-audit --no-fund
          npm test

      - name: Setup Python
        uses: actions/setup-python@v5
        with:
          python-version: '3.12'

      - name: Python agent tests
        working-directory: ai-sales-agent
        run: |
          python -m pip install -r requirements.txt
          python -m unittest discover -s tests -v
```

Until this is applied, JS/Python tests are validated locally only
(see PR F delivery report); PHP CI does not execute them.
