import { defineConfig, type CodeRabbitConfig } from "@coderabbitai/config";

export default defineConfig(({ pr }): CodeRabbitConfig => {
    const isRelease = pr?.headBranch === "develop" && pr.baseBranch === "main";

    return {
        reviews: {
            auto_review: {
                enabled: !isRelease,
                base_branches: ["^develop$"],
            },
            review_status: !isRelease,
        },
    };
});
