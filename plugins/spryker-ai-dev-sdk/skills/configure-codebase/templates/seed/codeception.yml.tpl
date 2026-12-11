namespace: {{NS}}Test\Shared\Example

paths:
    tests: .
    data: _data
    support: _support
    output: _output

coverage:
    enabled: true
    remote: false
    whitelist: { include: ['../../../../src/*'] }

suites:
    Example:
        path: Example
        actor: ExampleTester
        modules:
            enabled:
                - Asserts
                - \{{SHIPPED}}Test\Shared\Testify\Helper\Environment
                - \SprykerTest\Shared\Testify\Helper\LocatorHelper:
                    projectNamespaces: ['{{NS}}', '{{SHIPPED}}']
