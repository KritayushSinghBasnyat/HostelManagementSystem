# Unit test scope and limitations

- The password helper is tested with synthetic values only.
- Role guard functions are not unit tested here: they inspect session state, query the database, and redirect/exit on denied access. Testing them would require a web request or a database fixture.
- CSRF helpers are not unit tested here because they read and write the global session array. This suite avoids changing session state.
- No application workflows, real accounts, database data, or production configuration are used.
- No database integration tests, PHPUnit-wide test discovery, PHPStan analysis, or security scan is included in this stage.