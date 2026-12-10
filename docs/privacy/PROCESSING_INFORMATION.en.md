# Processing information response

[Русский](PROCESSING_INFORMATION.md) · English

DSAR response `processing_information` in Core is constructed `ProcessingInformationService` by the information providers regarding the subject and deployment definitions. It includes: whether processing has occurred, basis and purpose codes, methods, categories and sources, periods, procedures, recipients, processors, transfer decisions and compliance measures. It does not list records of other subjects. Self-service and verified representative routes use the existing DSAR authorization boundary.

Submission records store the hash and execution metadata through `DataSubjectRequestExecutionService`; the response body is never stored in evidence. The request deadline is considered met only upon successful submission. Deployment must fill in complete definitions for purposes, roles, recipients, processors, and transfers before using this response in production operation.
