# Container image security

[Русский](IMAGE_SECURITY.md) · English

- Collect images from secured base images and verify the final images using digest.
- Study the full scanner report from CI and the individual vulnerability checks, for which a fix is available. The report includes the scanner version, the vulnerability base, and the image digest.
- When vulnerabilities are detected, update the affected image or package, and perform a build and regression testing. The decision on the residual risk is made by the platform security manager. Specify the responsible person, risk reduction measures, and the date of review.

[Release conditions](READINESS.en.md).
