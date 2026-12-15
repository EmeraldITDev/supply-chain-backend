# SCM Backend Environment Matrix

| Environment | Hosting | Database | Deployment/evidence | Status |
|---|---|---|---|---|
| Production | cPanel, `scm-api.emeraldcfze.com` | MySQL via phpMyAdmin | `.github/workflows/deploy.yml` | Implementation verified |
| Automated tests | GitHub Actions or local runner | SQLite in-memory | `phpunit.xml`, targeted SCM workflows | Implementation verified |
| Local development | Developer workstation | Configured through `.env` | `README.md` setup instructions | Pending confirmation per developer setup |

Production credentials, database names and deployment tokens are intentionally not recorded here. High-risk migration policy is defined in `docs/governance/change-management.md`.
