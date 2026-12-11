# Fixture: form types used as fields

Used by `../CoverageGapsTest.php`. A test run copies `../fixture/src` and this `src/` into a temporary project.
`FormController::indexAction()` creates `GizmoParentForm`, which adds `GizmoDetailsForm` (as `X::class`) and
`GizmoLabelForm` (as a class name string) as fields. Both nested forms are reported with the controller action as
"test via" and neither is reported as unused.
