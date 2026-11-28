## Summary

<!-- What does this change do, and why? -->

## Related issues

<!-- e.g. Closes #123 -->

## Type of change

- [ ] Bug fix
- [ ] New feature
- [ ] Refactor / cleanup
- [ ] Infrastructure / CI
- [ ] Documentation

## Checklist

- [ ] Tests added or updated, and `make test` passes
- [ ] Any new endpoint that changes state requires a token (or is explicitly listed as public in `backend/src/Api/Application.php`)
- [ ] No secrets, tokens or real credentials in the diff
- [ ] New environment variables are documented in `.env.example`
- [ ] Error responses do not expose exception messages to clients
